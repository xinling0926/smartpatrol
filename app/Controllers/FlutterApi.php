<?php

namespace App\Controllers;

use App\Libraries\FlutterApi\LoginV2;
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
     * @param callable(array<string, string>): array<string, mixed> $handler
     */
    private function respond(callable $handler): ResponseInterface
    {
        if (! $this->request->is('post')) {
            $data = ['status' => 'error', 'info' => 'method not allowed'];
        } else {
            try {
                $data = $handler($this->params());
            } catch (\Throwable $e) {
                log_message('error', '[FlutterApi] ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
                $data = ['status' => 'error', 'info' => self::SERVER_ERROR];
            }
        }

        return $this->response
            ->setStatusCode(200)
            ->setContentType('application/json', 'UTF-8')
            ->setBody(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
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
}
