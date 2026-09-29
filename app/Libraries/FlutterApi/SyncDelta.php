<?php

namespace App\Libraries\FlutterApi;

use App\Libraries\DeviceAuth;
use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\BaseConnection;
use Config\Database;

/**
 * Flutter 版增量同步(webapi/syncdelta)。
 *
 * 資料範圍比照舊版 login zip:
 * - sys01 / ent10 / fmd10:設備所屬企業(dev0102)全部,不套部門限定(停用列也送,client 自行過濾)
 * - fmd01:企業內 fmd0108 ∈ (2,3,4);設備有限定部門(dev0103)時只含該部門及其所有下級
 * - fmd02~fmd09:只給 fmd0108=2 的表單;表單在增量內 → 其子表全量重送
 *   (子表是 checkOut 時複製、commit 只更新 fmd01,子表時間戳可能早於 client 的 max)
 * Flutter 版新增:ent01 = 自己的企業;dev01 = 自己這台;dev03 = 企業內廣播(dev0302=0)+ 指定本機;
 * 子表自身時間戳較新的列(如 regtags 登錄 NFC)也會送。tag01/tag10 在正式庫不存在,不回傳。
 *
 * 時間戳比較沿用舊版 (z2 > ts OR z4 > ts);輸出的 {表}z4 = z4 ?? z2(新增列只有 z2)。
 * 不合法的時間戳視同空字串(全量)。只回傳有資料的表;表單相關列超過上限時在 z4 邊界截斷並回 more=true。
 */
final class SyncDelta
{
    /** 子表 => 指向 fmd0101 的欄位 */
    private const CHILDREN = [
        'fmd02' => 'fmd0202', 'fmd03' => 'fmd0302', 'fmd04' => 'fmd0402', 'fmd05' => 'fmd0502',
        'fmd06' => 'fmd0602', 'fmd07' => 'fmd0702', 'fmd08' => 'fmd0802', 'fmd09' => 'fmd0902',
    ];

    /** sys01 下發欄位:沿用舊版 login zip(離線登入需要 sys0105/sys0106),不含登入時間、重設碼、記住我等 */
    private const SYS01_COLUMNS = [
        'sys0101', 'sys0102', 'sys0103', 'sys0104', 'sys0105', 'sys0106', 'sys0107', 'sys0108',
        'sys0110', 'sys0111', 'sys0117', 'sys0121', 'sys01z1', 'sys01z2', 'sys01z3', 'sys01z4',
    ];

    /** dev01 下發欄位:不含 dev0113(硬體資訊 JSON) */
    private const DEV01_COLUMNS = [
        'dev0101', 'dev0102', 'dev0103', 'dev0104', 'dev0105', 'dev0106', 'dev0107', 'dev0108',
        'dev0109', 'dev0110', 'dev0111', 'dev0112', 'dev01z1', 'dev01z2', 'dev01z3', 'dev01z4',
    ];

    private const TIMESTAMP = '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/';

    /** whereIn 每批最多幾個 id */
    private const CHUNK = 500;

    private DeviceAuth $auth;
    private BaseConnection $db;
    private int $maxRows;

    public function __construct(DeviceAuth $auth, ?BaseConnection $db = null, ?int $maxRows = null)
    {
        $this->auth = $auth;
        $this->db = $db ?? Database::connect();
        $this->maxRows = $maxRows ?? config('FlutterApi')->syncMaxRows;
    }

    /**
     * @param object               $device DeviceAuth::find() 回傳的設備列(已通過檢核)
     * @param array<string, string> $params 請求參數(含各表 {表}z4)
     *
     * @return array<string, mixed>
     */
    public function build(object $device, array $params): array
    {
        $ent = (int) $device->dev0102;
        $dev = (int) $device->dev0101;
        $entDepts = $this->enterpriseDepartments($ent);
        $out = ['status' => 'success'];

        if ($entDepts !== []) {
            $this->put($out, 'sys01', $this->rows(
                $this->db->table('sys01')->select(self::SYS01_COLUMNS)->whereIn('sys0110', $entDepts),
                'sys01',
                $this->ts($params, 'sys01')
            ));
        }
        $this->put($out, 'ent01', $this->rows($this->db->table('ent01')->where('ent0101', $ent), 'ent01', $this->ts($params, 'ent01')));
        $this->put($out, 'ent10', $this->rows($this->db->table('ent10')->where('ent1002', $ent), 'ent10', $this->ts($params, 'ent10')));
        $this->put($out, 'dev01', $this->rows(
            $this->db->table('dev01')->select(self::DEV01_COLUMNS)->where('dev0101', $dev),
            'dev01',
            $this->ts($params, 'dev01')
        ));
        $this->put($out, 'dev03', $this->rows(
            $this->db->table('dev03')->where('dev0310', $ent)->whereIn('dev0302', [0, $dev]),
            'dev03',
            $this->ts($params, 'dev03')
        ));

        $scope = $this->auth->departmentScope($device);
        $formDepts = $scope === null ? $entDepts : array_values(array_intersect($entDepts, $scope));
        if ($formDepts !== []) {
            $forms = $this->forms($formDepts, $params);
            foreach ($forms['rows'] as $table => $rows) {
                $this->put($out, $table, $rows);
            }
            if ($forms['more']) {
                $out['more'] = true;
            }
        }

        $this->put($out, 'fmd10', $this->rows($this->db->table('fmd10')->where('fmd1012', $ent), 'fmd10', $this->ts($params, 'fmd10')));

        return $out;
    }

    /**
     * 表單與子表。
     *
     * @param list<int>             $depts 可見部門
     * @param array<string, string> $params
     *
     * @return array{rows: array<string, list<array<string, mixed>>>, more: bool}
     */
    private function forms(array $depts, array $params): array
    {
        $builder = $this->db->table('fmd01')->whereIn('fmd0108', [2, 3, 4])->whereIn('fmd0102', $depts);
        $forms = $this->rows($builder, 'fmd01', $this->ts($params, 'fmd01'));
        usort($forms, static fn (array $a, array $b): int => [(string) $a['fmd01z4'], (int) $a['fmd0101']] <=> [(string) $b['fmd01z4'], (int) $b['fmd0101']]);

        $childCounts = $this->childCounts(self::activeIds($forms));

        // 依生效 z4 由舊到新累積;超過上限就在「z4 邊界」截斷:同一個 z4 的表單不可拆開,
        // 否則 client 以 max(fmd01z4) 續拉(嚴格大於)會漏掉同秒的其餘表單。
        $included = [];
        $count = 0;
        $boundary = null;
        $more = false;
        foreach ($forms as $form) {
            $z4 = (string) $form['fmd01z4'];
            if ($count >= $this->maxRows && $z4 !== $boundary) {
                $more = true;
                break;
            }
            $included[] = $form;
            $count += 1 + ($childCounts[(int) $form['fmd0101']] ?? 0);
            $boundary = $z4;
        }

        $sentIds = self::activeIds($included);
        $pendingIds = array_slice(self::activeIds($forms), count($sentIds));
        $otherIds = array_values(array_diff($this->activeFormIds($depts), $sentIds, $pendingIds));

        $rows = ['fmd01' => $included];
        foreach (self::CHILDREN as $table => $fk) {
            // 增量內的表單:子表全量重送
            $childRows = $this->childRows($table, $fk, $sentIds, '');
            // 其他啟用中的表單:只送子表自身時間戳較新的列(client 該表為空時,表單增量已涵蓋,不另查)
            $ts = $this->ts($params, $table);
            if ($ts !== '') {
                $childRows = array_merge($childRows, $this->childRows($table, $fk, $otherIds, $ts));
            }
            $rows[$table] = $childRows;
        }

        return ['rows' => $rows, 'more' => $more];
    }

    /**
     * @param list<int> $formIds
     *
     * @return array<int, int> fmd0101 => 子表總列數
     */
    private function childCounts(array $formIds): array
    {
        $counts = [];
        foreach (array_chunk($formIds, self::CHUNK) as $chunk) {
            foreach (self::CHILDREN as $table => $fk) {
                $result = $this->db->table($table)->select($fk)->selectCount($fk, 'n')
                    ->whereIn($fk, $chunk)->groupBy($fk)->get()->getResultArray();
                foreach ($result as $row) {
                    $counts[(int) $row[$fk]] = ($counts[(int) $row[$fk]] ?? 0) + (int) $row['n'];
                }
            }
        }

        return $counts;
    }

    /**
     * @param list<int> $formIds
     *
     * @return list<array<string, mixed>>
     */
    private function childRows(string $table, string $fk, array $formIds, string $ts): array
    {
        $rows = [];
        foreach (array_chunk($formIds, self::CHUNK) as $chunk) {
            $rows = array_merge($rows, $this->rows($this->db->table($table)->whereIn($fk, $chunk), $table, $ts));
        }

        return $rows;
    }

    /**
     * @param list<int> $depts
     *
     * @return list<int> 可見部門內所有啟用中(fmd0108=2)的表單 id
     */
    private function activeFormIds(array $depts): array
    {
        $rows = $this->db->table('fmd01')->select('fmd0101')->where('fmd0108', 2)->whereIn('fmd0102', $depts)->get()->getResultArray();

        return array_map(static fn (array $row): int => (int) $row['fmd0101'], $rows);
    }

    /** @return list<int> */
    private function enterpriseDepartments(int $ent): array
    {
        $rows = $this->db->table('ent10')->select('ent1001')->where('ent1002', $ent)->get()->getResultArray();

        return array_map(static fn (array $row): int => (int) $row['ent1001'], $rows);
    }

    /**
     * @param list<array<string, mixed>> $forms
     *
     * @return list<int> 其中啟用中(fmd0108=2)表單的 id,保持原順序
     */
    private static function activeIds(array $forms): array
    {
        $ids = [];
        foreach ($forms as $form) {
            if ((int) $form['fmd0108'] === 2) {
                $ids[] = (int) $form['fmd0101'];
            }
        }

        return $ids;
    }

    /** @return list<array<string, mixed>> */
    private function rows(BaseBuilder $builder, string $table, string $ts): array
    {
        if ($ts !== '') {
            $builder->groupStart()->where("{$table}z2 >", $ts)->orWhere("{$table}z4 >", $ts)->groupEnd();
        }

        $rows = [];
        foreach ($builder->get()->getResultArray() as $row) {
            $row["{$table}z4"] = $row["{$table}z4"] ?? $row["{$table}z2"] ?? null;
            $rows[] = $row;
        }

        return $rows;
    }

    /** @param array<string, string> $params */
    private function ts(array $params, string $table): string
    {
        $value = trim((string) ($params["{$table}z4"] ?? ''));

        return preg_match(self::TIMESTAMP, $value) === 1 ? $value : '';
    }

    /** @param list<array<string, mixed>> $rows */
    private function put(array &$out, string $table, array $rows): void
    {
        if ($rows !== []) {
            $out[$table] = $rows;
        }
    }
}
