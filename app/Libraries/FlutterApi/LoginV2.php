<?php

namespace App\Libraries\FlutterApi;

use App\Libraries\DeviceAuth;
use App\Libraries\User;
use App\Models\Ent02Model;
use App\Models\Sys01Model;
use CodeIgniter\Database\BaseConnection;
use Config\Database;

/**
 * Flutter 版線上登入(webapi/loginV2)。檢核順序與訊息比照舊版 Webapi::login,差異:
 * - 成功回 token(綁定設備),不打包 zip(資料改由 syncdelta 同步)
 * - 帳號不存在與密碼錯誤回同一訊息(避免帳號探測)
 * - dev0107(推播 token)只在登入成功後寫入;失敗一律 status=error
 * - 企業歸屬檢查在寫入任何成功紀錄之前
 * - 帳號不存在也計入登入嘗試次數(舊版不計)
 * - dev0111 存 'v' + version 截斷至 10 字元(不做舊版的數字版本對照表)
 * - AD 帳號登入成功時,除同步本地密碼雜湊外,也標記 sys01 已異動(touchUpdated),讓 syncdelta 帶到其他設備
 * - AD 驗證拋例外(設定/連線錯誤)不當成密碼錯誤:不計入嘗試次數,由 controller 記 error log 並回通用伺服器錯誤
 */
final class LoginV2
{
    private BaseConnection $db;
    private DeviceAuth $auth;
    private ApiToken $tokens;
    private User $user;
    private Sys01Model $sys01;

    public function __construct(?BaseConnection $db = null, ?DeviceAuth $auth = null, ?ApiToken $tokens = null, ?User $user = null)
    {
        $this->db = $db ?? Database::connect();
        $this->auth = $auth ?? new DeviceAuth($this->db);
        $this->tokens = $tokens ?? new ApiToken($this->db);
        $this->user = $user ?? new User();
        $this->sys01 = model(Sys01Model::class);
    }

    /**
     * @param array<string, string> $p 已 trim 的 POST 參數
     *
     * @return array<string, mixed>
     */
    public function handle(array $p): array
    {
        $identity = $p['user'] ?? '';
        $password = $p['pass'] ?? '';
        if ($identity === '') {
            return self::error(lang('Webapi.sys0102_empty'));
        }
        if ($password === '') {
            return self::error(lang('Webapi.sys0105_empty'));
        }

        [$code, $device] = $this->auth->find((int) ($p['dev0101'] ?? 0), $p['dev0105'] ?? '');
        if ($code !== DeviceAuth::OK) {
            return self::error(self::deviceMessage($code));
        }

        if ($this->quietly(fn () => $this->user->isTimeLockedOut($identity), false)) {
            $this->quietly(fn () => $this->user->addLoginLog($identity, 1, 4));

            return self::error(sprintf('%s，%s', lang('Webapi.user_lock'), lang('Webapi.contact_admin')));
        }

        $account = $this->sys01->checkUserByIdentity($identity);
        if ($account === null || ! $this->verifyPassword($account, $identity, $password)) {
            $this->quietly(fn () => $this->user->increaseLoginAttempts($identity));

            return self::error(lang('Webapi.user_login_fail'));
        }

        $sys0101 = (int) $account->sys0101;
        if ((int) $account->sys0108 === 0) {
            $this->quietly(fn () => $this->user->addLoginLog($identity, 1, 3, $sys0101));

            return self::error(lang('Webapi.sys01_not_enable'));
        }
        if (! DeviceAuth::inScope($account, $this->auth->departmentScope($device))) {
            return self::error(sprintf(lang('Webapi.dev01_format01'), $device->ent1004 ?? ''));
        }
        if (! $this->auth->userInEnterprise($account, $device)) {
            return self::error(lang('Webapi.ent01_not_exists'));
        }

        $this->sys01->updateLastLogin($sys0101);
        $this->quietly(fn () => $this->user->clearLoginAttempts($identity));
        $this->quietly(fn () => $this->user->addLoginLog($identity, 1, 1, $sys0101));
        $this->recordDevice($device, $p);

        return [
            'status'  => 'success',
            'info'    => lang('Webapi.user_login_success'),
            'token'   => $this->tokens->issue($sys0101, (int) $device->dev0101),
            'sys0101' => $sys0101,
            'set01'   => $this->settings((int) $device->dev0102),
        ];
    }

    private function verifyPassword(object $account, string $identity, string $password): bool
    {
        if ((string) ($account->sys0121 ?? '0') === '1') {
            // AD 帳號:比照舊版,AD 驗證通過後把密碼同步成本地雜湊(供離線登入),
            // 並標記異動讓 syncdelta 把新雜湊帶到其他設備
            // adVerify 回 false 才是密碼錯誤;例外(AD 設定/連線問題)是基礎設施錯誤,刻意往上拋,
            // 由 FlutterApi::respond 記 error log 並回伺服器錯誤,且不計入登入嘗試次數
            if (! $this->user->adVerify($identity, $password)) {
                return false;
            }
            $this->user->changePassword((int) $account->sys0101, $password);
            $this->sys01->touchUpdated((int) $account->sys0101);

            return true;
        }

        return $this->user->passwordVerify((string) ($account->sys0105 ?? ''), $password, (string) ($account->sys0106 ?? ''));
    }

    /** @param array<string, string> $p */
    private function recordDevice(object $device, array $p): void
    {
        $data = [
            'dev0109' => date('Y-m-d H:i:s'),
            'dev0111' => mb_substr('v' . ($p['version'] ?? ''), 0, 10),
            'dev0113' => json_encode([
                'display'   => $p['os_display'] ?? '',
                'release'   => $p['os_release'] ?? '',
                'model'     => $p['os_model'] ?? '',
                'androidid' => $p['os_id'] ?? '',
                'sim'       => $p['os_sim'] ?? '',
                'serial'    => $p['os_serial'] ?? '',
                'imei'      => $p['os_imei'] ?? '',
            ]),
        ];

        // dev0107 是 varchar(30)(舊版百度推播 channel id);放不下的(如 FCM token)先不寫,待 FCM 里程碑擴欄
        $push = $p['dev0107'] ?? '';
        if ($push !== '' && $push !== 'null' && mb_strlen($push) <= 30) {
            $data['dev0107'] = $push;
        }

        // 原生更新、不動 dev01z4(比照舊版;心跳類欄位不需要同步)
        $this->db->table('dev01')->where('dev0101', (int) $device->dev0101)->update($data);
    }

    /** @return list<array{set0102: string, set0103: int|string}> */
    private function settings(int $ent): array
    {
        $licenses = model(Ent02Model::class);
        $power = $this->db->table('sys10')->select('sys1003')->where('sys1002', 'power_low_alert')->get()->getRow();

        return [
            ['set0102' => 'pad03_enable', 'set0103' => $licenses->getLicenseCount('smart_patrol_of2', $ent) > 0 ? 1 : 0],
            ['set0102' => 'pad04_enable', 'set0103' => $licenses->getLicenseCount('smart_patrol_photo', $ent) > 0 ? 1 : 0],
            ['set0102' => 'power_low_alert', 'set0103' => $power->sys1003 ?? '20'],
        ];
    }

    /**
     * 舊版登入紀錄/鎖定表(log01/log02)欄位型別與 User 程式不一致,可能拋例外;
     * 記 error(production 的 log 門檻為 4,warning 會被丟棄)後回傳 $fallback,不讓登入因此失敗。
     * 只記例外類別與訊息,不記密碼或 token。
     */
    private function quietly(callable $fn, mixed $fallback = null): mixed
    {
        try {
            return $fn();
        } catch (\Throwable $e) {
            log_message('error', '[loginV2] ' . get_class($e) . ': ' . $e->getMessage());

            return $fallback;
        }
    }

    private static function deviceMessage(string $code): string
    {
        return $code === DeviceAuth::NOT_FOUND
            ? lang('Webapi.dev01_not_exists')
            : sprintf('%s，%s', lang('Webapi.' . $code), lang('Webapi.cannot_login'));
    }

    /** @return array{status: string, info: string} */
    private static function error(string $info): array
    {
        return ['status' => 'error', 'info' => $info];
    }
}
