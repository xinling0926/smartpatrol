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
 * Flutter 版新增:ent01 = 自己的企業;dev01 = 自己這台;dev03 = 企業內廣播(dev0302=0)+ 指定本機。
 * dev03 只送近 syncMessageDays(預設 30)天內發送或修改過的訊息。
 * tag01/tag10 在正式庫不存在,不回傳。
 *
 * 增量規則:
 * 1. 列的生效時間戳 = max(z2, z4)(新增只寫 z2、更新寫 z4);篩選沿用舊版 (z2 > ts OR z4 > ts),
 *    輸出的 {表}z4 = 生效時間戳。不合法或空的時間戳 = 該表全量。
 * 2. 沉澱:頂層表只送 z2、z4 都早於「現在 − SETTLE_SECONDS」的列,同一秒稍後才 commit 的列留到下次,
 *    否則 client 以 max 嚴格大於續拉會永久漏掉。
 * 3. 子表自身異動(其他啟用表單):只看 z4 > min(client 的 max, 現在 − CHILD_LOOKBACK_DAYS 天)——regtags 以裝置時間
 *    寫 fmd09z4,離線晚上傳的列可能早於 client 的 max;回看跟著真實時間,重送在期限後自然停止,
 *    client 的 max 被未來時間污染也不影響。複製產生的子表只有 z2,會隨表單送出,不在此重送。
 * 4. 範圍變動:client 已同步過且本機 dev01 列有異動(含 z2/z4 原為 NULL 的設備)→ 全部表改全量;
 *    限定部門的設備,範圍內的部門有異動 → 表單相關表改全量。強制全量時,client 本地已有表單才不截斷
 *    (其 max 可能早已大於這批的邊界);本地沒有表單時照常分頁。
 *    已知限制:部門跨企業搬移時,不限部門的設備不會重置(罕見,文件記載)。
 * 5. 表單相關列超過上限時在生效 z4 的邊界截斷並回 more=true(同一 z4 不拆開)。
 */
final class SyncDelta
{
    /** 子表 => 指向 fmd0101 的欄位 */
    private const CHILDREN = [
        'fmd02' => 'fmd0202', 'fmd03' => 'fmd0302', 'fmd04' => 'fmd0402', 'fmd05' => 'fmd0502',
        'fmd06' => 'fmd0602', 'fmd07' => 'fmd0702', 'fmd08' => 'fmd0802', 'fmd09' => 'fmd0902',
    ];

    /** 本端點下發的表(client 送來的時間戳以這些表為準) */
    private const TABLES = [
        'sys01', 'ent01', 'ent10', 'dev01', 'dev03',
        'fmd01', 'fmd02', 'fmd03', 'fmd04', 'fmd05', 'fmd06', 'fmd07', 'fmd08', 'fmd09', 'fmd10',
    ];

    /** 表單相關表(部門樹異動時改全量) */
    private const FORM_TABLES = ['fmd01', 'fmd02', 'fmd03', 'fmd04', 'fmd05', 'fmd06', 'fmd07', 'fmd08', 'fmd09'];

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

    /** 沉澱秒數(見類別說明 2) */
    private const SETTLE_SECONDS = 2;

    /** 子表自身異動回看天數(見類別說明 3) */
    private const CHILD_LOOKBACK_DAYS = 30;

    private DeviceAuth $auth;
    private BaseConnection $db;
    private int $maxRows;
    private string $settledBefore = '';

    public function __construct(DeviceAuth $auth, ?BaseConnection $db = null, ?int $maxRows = null)
    {
        $this->auth = $auth;
        $this->db = $db ?? Database::connect();
        $this->maxRows = max(1, $maxRows ?? config('FlutterApi')->syncMaxRows);
    }

    /**
     * @param object                $device DeviceAuth::find() 回傳的設備列(已通過檢核)
     * @param array<string, string> $params 請求參數(含各表 {表}z4)
     *
     * @return array<string, mixed>
     */
    public function build(object $device, array $params): array
    {
        $this->settledBefore = date('Y-m-d H:i:s', time() - self::SETTLE_SECONDS);
        $ent = (int) $device->dev0102;
        $dev = (int) $device->dev0101;
        $ts = [];
        foreach (self::TABLES as $table) {
            $ts[$table] = $this->ts($params, $table);
        }
        $out = ['status' => 'success'];

        // 規則 4:本機設備有異動(可能改了企業或限定部門)→ 全部改全量。
        // 以「client 已同步過 + 本次回傳了有生效時間戳的本機列」判斷:原生 insert 建立的設備 z2/z4 皆 NULL,
        // client 送來的 dev01z4 會是空字串,不能只看 dev01 的時間戳。
        $synced = array_filter($ts, static fn (string $value): bool => $value !== '') !== [];
        // 強制全量時,只有 client 本地已有表單才需要不截斷(其 max 可能早已大於這批的邊界);
        // 本地沒有表單時照常分頁,client 的 max 由各批邊界決定
        $clientHasForms = $ts['fmd01'] !== '';
        $dev01 = $this->rows($this->db->table('dev01')->select(self::DEV01_COLUMNS)->where('dev0101', $dev), 'dev01', $ts['dev01']);
        $this->put($out, 'dev01', $dev01);
        $resetForms = false;
        if ($synced && $dev01 !== [] && $dev01[0]['dev01z4'] !== null) {
            $ts = array_fill_keys(self::TABLES, '');
            $resetForms = true;
        }

        // 規則 4:限定部門的設備,範圍內的部門有異動(新增/搬入/改名)→ 表單相關表改全量
        $scope = $this->auth->departmentScope($device);
        $ent10 = $this->rows($this->db->table('ent10')->where('ent1002', $ent), 'ent10', $ts['ent10']);
        $this->put($out, 'ent10', $ent10);
        $changedDepts = array_map(static fn (array $row): int => (int) $row['ent1001'], $ent10);
        if ($scope !== null && $ts['ent10'] !== '' && array_intersect($changedDepts, $scope) !== []) {
            foreach (self::FORM_TABLES as $table) {
                $ts[$table] = '';
            }
            $resetForms = true;
        }

        $entDepts = $this->enterpriseDepartments($ent);
        if ($entDepts !== []) {
            $this->put($out, 'sys01', $this->rows(
                $this->db->table('sys01')->select(self::SYS01_COLUMNS)->whereIn('sys0110', $entDepts),
                'sys01',
                $ts['sys01']
            ));
        }
        $this->put($out, 'ent01', $this->rows($this->db->table('ent01')->where('ent0101', $ent), 'ent01', $ts['ent01']));
        // 訊息只送近 syncMessageDays 天內發送或修改過的(首次同步不帶下多年歷史)
        $messageSince = date('Y-m-d H:i:s', time() - max(1, config('FlutterApi')->syncMessageDays) * 86400);
        $this->put($out, 'dev03', $this->rows(
            $this->db->table('dev03')->where('dev0310', $ent)->whereIn('dev0302', [0, $dev])
                ->groupStart()->where('dev03z2 >=', $messageSince)->orWhere('dev03z4 >=', $messageSince)->groupEnd(),
            'dev03',
            $ts['dev03']
        ));

        $formDepts = $scope === null ? $entDepts : array_values(array_intersect($entDepts, $scope));
        if ($formDepts !== []) {
            $forms = $this->forms($formDepts, $ts, $resetForms && $clientHasForms);
            foreach ($forms['rows'] as $table => $rows) {
                $this->put($out, $table, $rows);
            }
            if ($forms['more']) {
                $out['more'] = true;
            }
        }

        $this->put($out, 'fmd10', $this->rows($this->db->table('fmd10')->where('fmd1012', $ent), 'fmd10', $ts['fmd10']));

        return $out;
    }

    /**
     * 表單與子表。
     *
     * @param list<int>             $depts     可見部門
     * @param array<string, string> $ts        各表時間戳(已正規化)
     * @param bool                  $unbounded 強制全量時不截斷
     *
     * @return array{rows: array<string, list<array<string, mixed>>>, more: bool}
     */
    private function forms(array $depts, array $ts, bool $unbounded): array
    {
        $builder = $this->db->table('fmd01')->whereIn('fmd0108', [2, 3, 4])->whereIn('fmd0102', $depts);
        $forms = $this->rows($builder, 'fmd01', $ts['fmd01']);
        usort($forms, static fn (array $a, array $b): int => [(string) $a['fmd01z4'], (int) $a['fmd0101']] <=> [(string) $b['fmd01z4'], (int) $b['fmd0101']]);

        $childCounts = $this->childCounts(self::activeIds($forms));

        // 規則 5:依生效 z4 由舊到新累積;超過上限就在「z4 邊界」截斷:同一個 z4 的表單不可拆開,
        // 否則 client 以 max(fmd01z4) 續拉(嚴格大於)會漏掉同秒的其餘表單。
        $included = [];
        $count = 0;
        $boundary = null;
        $more = false;
        foreach ($forms as $form) {
            $z4 = (string) $form['fmd01z4'];
            if (! $unbounded && $count >= $this->maxRows && $z4 !== $boundary) {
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
            $rows[$table] = array_merge(
                // 增量內的表單:子表全量重送
                $this->childRows($table, $fk, $sentIds),
                // 其他啟用中的表單:子表自身異動(規則 3);client 該表為空(ts='')時為全量
                $this->childOwnChanges($table, $fk, $otherIds, $ts[$table])
            );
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
     * @return list<array<string, mixed>> 這些表單的全部子表列
     */
    private function childRows(string $table, string $fk, array $formIds): array
    {
        $rows = [];
        foreach (array_chunk($formIds, self::CHUNK) as $chunk) {
            $rows = array_merge($rows, $this->rows($this->db->table($table)->whereIn($fk, $chunk), $table, '', false));
        }

        return $rows;
    }

    /**
     * 規則 3:子表自身異動。ts 為空 → 這些表單的全部子表;否則只看 z4 > min(ts, 現在 − CHILD_LOOKBACK_DAYS 天)。
     * 不套沉澱過濾:裝置時間可能在未來,套了會永遠送不出。
     *
     * @param list<int> $formIds
     *
     * @return list<array<string, mixed>>
     */
    private function childOwnChanges(string $table, string $fk, array $formIds, string $ts): array
    {
        $since = $ts === '' ? '' : min($ts, date('Y-m-d H:i:s', time() - self::CHILD_LOOKBACK_DAYS * 86400));
        $rows = [];
        foreach (array_chunk($formIds, self::CHUNK) as $chunk) {
            $builder = $this->db->table($table)->whereIn($fk, $chunk);
            if ($since !== '') {
                $builder->where("{$table}z4 >", $since);
            }
            $rows = array_merge($rows, $this->rows($builder, $table, '', false));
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

    /**
     * 取列並把 {表}z4 換成生效時間戳(規則 1);$settled 為 true 時套沉澱過濾(規則 2)。
     *
     * @return list<array<string, mixed>>
     */
    private function rows(BaseBuilder $builder, string $table, string $ts, bool $settled = true): array
    {
        if ($ts !== '') {
            $builder->groupStart()->where("{$table}z2 >", $ts)->orWhere("{$table}z4 >", $ts)->groupEnd();
        }
        if ($settled) {
            $builder->groupStart()->where("{$table}z2", null)->orWhere("{$table}z2 <", $this->settledBefore)->groupEnd()
                ->groupStart()->where("{$table}z4", null)->orWhere("{$table}z4 <", $this->settledBefore)->groupEnd();
        }

        $rows = [];
        foreach ($builder->get()->getResultArray() as $row) {
            $row["{$table}z4"] = self::effective($row, $table);
            $rows[] = $row;
        }

        return $rows;
    }

    /** 生效時間戳 = max(z2, z4),NULL 忽略;皆 NULL 回 NULL。 */
    private static function effective(array $row, string $table): ?string
    {
        $z2 = $row["{$table}z2"] ?? null;
        $z4 = $row["{$table}z4"] ?? null;
        if ($z2 === null || $z4 === null) {
            return $z4 ?? $z2;
        }

        return max((string) $z2, (string) $z4);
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
