<?php

namespace App\Libraries\FlutterApi;

use CodeIgniter\Database\BaseConnection;
use Config\Database;

/**
 * Flutter 版 API token(loginV2 發出、syncdelta 驗證)。
 *
 * - 明文為 64 字元隨機 hex,只在 issue() 回傳一次;DB(api01)只存 SHA-256
 * - 綁定設備 dev0101;同一台設備重新登入即作廢舊 token(一台設備同時只有一組有效 token)
 * - 到期時間滑動:每次驗證成功從當下順延 tokenTtlDays 天
 */
final class ApiToken
{
    private BaseConnection $db;
    private int $ttlDays;

    public function __construct(?BaseConnection $db = null, ?int $ttlDays = null)
    {
        $this->db = $db ?? Database::connect();
        $this->ttlDays = $ttlDays ?? config('FlutterApi')->tokenTtlDays;
    }

    /** 發出新 token(回傳明文);同設備舊 token 與所有已過期 token 一併刪除。 */
    public function issue(int $sys0101, int $dev0101): string
    {
        $token = bin2hex(random_bytes(32));
        $now = date('Y-m-d H:i:s');

        $this->db->transStart();
        $this->db->table('api01')->where('api0104', $dev0101)->delete();
        $this->db->table('api01')->where('api0105 <', $now)->delete();
        $this->db->table('api01')->insert([
            'api0102' => hash('sha256', $token),
            'api0103' => $sys0101,
            'api0104' => $dev0101,
            'api0105' => $this->expiry(),
            'api0106' => null,
            'api01z2' => $now,
        ]);
        $this->db->transComplete();

        if (! $this->db->transStatus()) {
            throw new \RuntimeException('API token 寫入失敗');
        }

        return $token;
    }

    /** 驗證 token 是否有效且綁定此設備;成功順延到期並回傳 sys0101,否則回 null。 */
    public function verify(string $token, int $dev0101): ?int
    {
        if ($dev0101 <= 0 || preg_match('/^[0-9a-f]{64}$/', $token) !== 1) {
            return null;
        }

        $row = $this->db->table('api01')->where('api0102', hash('sha256', $token))->get()->getRow();
        $now = date('Y-m-d H:i:s');
        if ($row === null || (int) $row->api0104 !== $dev0101 || $row->api0105 < $now) {
            return null;
        }

        $this->db->table('api01')->where('api0101', $row->api0101)->update([
            'api0105' => $this->expiry(),
            'api0106' => $now,
        ]);

        return (int) $row->api0103;
    }

    /**
     * 從 Authorization 標頭取出 Bearer token;取不到回空字串。
     * Apache + php-fpm 經 .htaccess 改寫後標頭可能只剩 REDIRECT_HTTP_AUTHORIZATION,由呼叫端一併傳入。
     */
    public static function bearer(string $authorization, string $redirectAuthorization = ''): string
    {
        $header = trim($authorization) !== '' ? $authorization : $redirectAuthorization;

        return preg_match('/^Bearer\s+(\S+)$/i', trim($header), $m) === 1 ? $m[1] : '';
    }

    private function expiry(): string
    {
        return date('Y-m-d H:i:s', time() + $this->ttlDays * 86400);
    }
}
