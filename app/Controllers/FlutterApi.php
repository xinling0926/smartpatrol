<?php

namespace App\Controllers;

use App\Libraries\DeviceAuth;
use App\Libraries\FlutterApi\ApkRelease;
use App\Libraries\FlutterApi\ApiToken;
use App\Libraries\FlutterApi\LoginV2;
use App\Libraries\FlutterApi\SyncDelta;
use App\Models\Sys01Model;
use CodeIgniter\Controller;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Flutter 版專用 webapi 端點(舊 Java 版不會呼叫),契約見 smartpatrol_flutter/docs/api-contract-m1.md。
 *
 * 刻意不繼承 BaseController(不需要後台頁面資訊),也不用 Webapi::jsonResponse(它會 exit、無法測試)。
 * 一律 HTTP 200 + JSON,失敗以 status=error 表示;未預期例外只記 log,回通用訊息。
 */
class FlutterApi extends Controller
{
    /** 契約固定字串:app 看到它就導回線上登入。 */
    public const TOKEN_INVALID = 'token 失效';

    public const SERVER_ERROR = '伺服器錯誤,請稍後再試';

    public function loginV2(): ResponseInterface
    {
        return $this->respond(static fn (array $p): array => (new LoginV2())->handle($p));
    }

    /**
     * 任何身分問題(設備不符/停用、token 無效/過期/不屬於此設備、token 使用者停用或不屬於設備企業)
     * 一律回 token 失效,由 app 導回線上登入(loginV2 會給出具體原因)。
     */
    public function syncdelta(): ResponseInterface
    {
        return $this->respond(function (array $p): array {
            $auth = new DeviceAuth();
            [$code, $device] = $auth->find((int) ($p['dev0101'] ?? 0), $p['dev0105'] ?? '');
            if ($code !== DeviceAuth::OK) {
                return self::tokenInvalid();
            }

            $token = ApiToken::bearer(
                $this->request->getHeaderLine('Authorization'),
                (string) ($this->request->getServer('REDIRECT_HTTP_AUTHORIZATION') ?? '')
            );
            $sys0101 = (new ApiToken())->verify($token, (int) $device->dev0101);
            if ($sys0101 === null) {
                return self::tokenInvalid();
            }

            $user = model(Sys01Model::class)->find($sys0101);
            if ($user === null || (int) $user->sys0108 === 0 || ! $auth->userInEnterprise($user, $device)) {
                return self::tokenInvalid();
            }

            return (new SyncDelta($auth))->build($device, $p);
        });
    }

    /**
     * Flutter 版(private flavor)最新 APK 資訊;匿名、無副作用(APK 本身放在公開目錄)。
     * 尚未發佈或設定不完整時 versionCode 為 0,app 視為沒有更新。
     */
    public function versionV2(): ResponseInterface
    {
        return $this->respond(static function (array $p): array {
            $release = (new ApkRelease())->current();
            if ($release === null) {
                return ['status' => 'success', 'info' => '', 'versionCode' => 0];
            }

            return ['status' => 'success', 'info' => '', 'package' => ApkRelease::PACKAGE] + $release;
        });
    }

    /**
     * @param callable(array<string, string>): array<string, mixed> $handler
     */
    private function respond(callable $handler): ResponseInterface
    {
        if (! $this->request->is('post')) {
            $body = self::encode(['status' => 'error', 'info' => 'method not allowed']);
        } else {
            try {
                $body = self::encode($handler($this->params()));
            } catch (\Throwable $e) {
                log_message('error', '[FlutterApi] ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
                $body = self::encode(['status' => 'error', 'info' => self::SERVER_ERROR]);
            }
        }

        return $this->response
            ->setStatusCode(200)
            ->setContentType('application/json', 'UTF-8')
            ->setBody($body);
    }

    /** @param array<string, mixed> $data */
    private static function encode(array $data): string
    {
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    }

    /** @return array<string, string> 已 trim 的 POST 字串參數 */
    private function params(): array
    {
        $params = [];
        foreach ((array) ($this->request->getPost() ?? []) as $key => $value) {
            if (is_string($value)) {
                $params[(string) $key] = trim($value);
            }
        }

        return $params;
    }

    /** @return array{status: string, info: string} */
    private static function tokenInvalid(): array
    {
        return ['status' => 'error', 'info' => self::TOKEN_INVALID];
    }
}
