<?php

namespace App\Libraries;

use App\Models\Ent10Model;
use CodeIgniter\Database\BaseConnection;
use Config\Database;

/**
 * 設備與使用者身分檢核(Flutter 版端點與舊版 changepass/changeface 共用)。
 * 非 OK 的狀態碼刻意與 Language/<語系>/Webapi.php 的 key 同名,呼叫端可直接 lang('Webapi.' . $code)。
 */
final class DeviceAuth
{
    public const OK = 'ok';
    public const NOT_FOUND = 'dev01_not_exists';
    public const NOT_ENABLED = 'dev01_not_enable';
    public const DISABLED = 'dev01_disable';
    public const ENT_DISABLED = 'ent10_disable';

    private BaseConnection $db;

    public function __construct(?BaseConnection $db = null)
    {
        $this->db = $db ?? Database::connect();
    }

    /**
     * 以 dev0101 + dev0105 找設備並檢查狀態(比照舊版 login:dev0106 0=未啟用、2=停用;企業 ent0104=0 停用)。
     * 兩者皆必填:BaseModel::getBy 會略過空字串條件,只比 dev0101 就能冒用別台設備。
     *
     * @return array{0: string, 1: object|null} [狀態碼, 設備列(含企業 ent0104、限定部門名稱 ent1004)]
     */
    public function find(int $dev0101, string $dev0105): array
    {
        $dev0105 = trim($dev0105);
        if ($dev0101 <= 0 || $dev0105 === '') {
            return [self::NOT_FOUND, null];
        }

        $device = $this->db->table('dev01')
            ->join('ent01', 'ent0101 = dev0102')
            ->join('ent10', 'ent1001 = dev0103', 'left')
            ->where('dev0101', $dev0101)
            ->where('dev0105', $dev0105)
            ->get()
            ->getRow();

        if ($device === null) {
            return [self::NOT_FOUND, null];
        }

        $status = (int) $device->dev0106;
        if ($status === 0) {
            return [self::NOT_ENABLED, $device];
        }
        if ($status === 2) {
            return [self::DISABLED, $device];
        }
        if ((int) $device->ent0104 === 0) {
            return [self::ENT_DISABLED, $device];
        }

        return [self::OK, $device];
    }

    /**
     * 設備限定部門(dev0103)及其所有下級;dev0103 為 0/NULL 時回 null(不限定)。
     *
     * @return list<int>|null
     */
    public function departmentScope(object $device): ?array
    {
        $root = (int) ($device->dev0103 ?? 0);
        if ($root === 0) {
            return null;
        }

        $ids = [$root];
        foreach (explode(',', model(Ent10Model::class)->getSubDepartmentId($root)) as $id) {
            if (trim($id) !== '') {
                $ids[] = (int) $id;
            }
        }

        return array_values(array_unique($ids));
    }

    /** 使用者部門(sys0110)是否屬於設備的企業(比照舊版 login 的 ent10 檢查)。 */
    public function userInEnterprise(object $user, object $device): bool
    {
        return $this->db->table('ent10')
            ->where('ent1001', (int) ($user->sys0110 ?? 0))
            ->where('ent1002', (int) $device->dev0102)
            ->countAllResults() > 0;
    }

    /** @param list<int>|null $scope departmentScope() 的結果 */
    public static function inScope(object $user, ?array $scope): bool
    {
        return $scope === null || in_array((int) ($user->sys0110 ?? 0), $scope, true);
    }
}
