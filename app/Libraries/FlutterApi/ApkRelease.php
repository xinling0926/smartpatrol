<?php

namespace App\Libraries\FlutterApi;

use CodeIgniter\Database\BaseConnection;
use Config\Database;

/**
 * Flutter 版 APK 發佈(private flavor 自動更新,webapi/versionV2)。
 *
 * 與舊 Java 版完全分開:檔案放 data/app_v2/、設定寫 sys10 的 app2_* 列;
 * 舊版的 app_* 設定、data/app/ 與 webapi/version 都不受影響。
 */
final class ApkRelease
{
    public const PACKAGE = 'tw.com.xinling.patrol';
    public const DIR = 'data/app_v2/';

    /** sys10 鍵 => 說明(sys1004);第一次發佈時建立 */
    private const KEYS = [
        'app2_version'      => 'Flutter 版 APK 版本名稱',
        'app2_version_num'  => 'Flutter 版 APK 版本號(versionCode)',
        'app2_download_url' => 'Flutter 版 APK 相對路徑',
        'app2_filesize'     => 'Flutter 版 APK 檔案大小(bytes)',
        'app2_sha256'       => 'Flutter 版 APK SHA-256',
    ];

    private BaseConnection $db;
    private string $root;

    public function __construct(?BaseConnection $db = null, ?string $root = null)
    {
        $this->db = $db ?? Database::connect();
        $this->root = rtrim($root ?? config('FlutterApi')->releaseRoot, '/') . '/';
    }

    /**
     * 解析 APK 的套件名與版本;不是合法 APK 或解析失敗回 null。
     *
     * @return array{packageName: string, versionCode: int, versionName: string}|null
     */
    public static function inspect(string $path): ?array
    {
        if (! is_file($path)) {
            return null;
        }

        try {
            $manifest = (new \ApkParser\Parser($path))->getManifest();

            return [
                'packageName' => (string) $manifest->getPackageName(),
                'versionCode' => (int) $manifest->getVersionCode(),
                'versionName' => (string) $manifest->getVersionName(),
            ];
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * 發佈新版:以伺服器產生的檔名 patrol-{versionCode}.apk 複製到 data/app_v2/,並寫入 sys10 app2_*。
     *
     * @param array{packageName?: string, versionCode?: int, versionName?: string} $apk inspect() 的結果
     *
     * @return array{versionCode: int, versionName: string, file: string, filesize: int, sha256: string}
     */
    public function publish(string $sourcePath, array $apk): array
    {
        if (($apk['packageName'] ?? '') !== self::PACKAGE) {
            throw new \InvalidArgumentException('不是 Flutter 版 APK(套件名稱不符)');
        }
        $code = (int) ($apk['versionCode'] ?? 0);
        $name = trim((string) ($apk['versionName'] ?? ''));
        if ($code <= 0 || $name === '') {
            throw new \InvalidArgumentException('APK 缺少版本資訊');
        }

        $dir = $this->root . self::DIR;
        if (! is_dir($dir) && ! mkdir($dir, 0755, true) && ! is_dir($dir)) {
            throw new \RuntimeException('無法建立目錄 ' . self::DIR);
        }
        $file = self::DIR . "patrol-{$code}.apk";
        if (! copy($sourcePath, $this->root . $file)) {
            throw new \RuntimeException('APK 儲存失敗');
        }
        clearstatcache(true, $this->root . $file);

        $release = [
            'versionCode' => $code,
            'versionName' => $name,
            'file'        => $file,
            'filesize'    => (int) filesize($this->root . $file),
            'sha256'      => (string) hash_file('sha256', $this->root . $file),
        ];
        $this->save([
            'app2_version'      => $release['versionName'],
            'app2_version_num'  => (string) $release['versionCode'],
            'app2_download_url' => $release['file'],
            'app2_filesize'     => (string) $release['filesize'],
            'app2_sha256'       => $release['sha256'],
        ]);

        return $release;
    }

    /**
     * 目前發佈的版本。未發佈、設定不完整、檔案不存在或大小與設定不符 → null。
     *
     * @return array{versionCode: int, versionName: string, file: string, filesize: int, sha256: string}|null
     */
    public function current(): ?array
    {
        $rows = $this->db->table('sys10')->select('sys1002, sys1003')->whereIn('sys1002', array_keys(self::KEYS))->get()->getResultArray();
        $values = array_column($rows, 'sys1003', 'sys1002');

        $code = (int) ($values['app2_version_num'] ?? 0);
        $file = (string) ($values['app2_download_url'] ?? '');
        $sha = (string) ($values['app2_sha256'] ?? '');
        $size = (int) ($values['app2_filesize'] ?? 0);
        if ($code <= 0 || $file === '' || $size <= 0 || preg_match('/^[0-9a-f]{64}$/', $sha) !== 1) {
            return null;
        }

        $path = $this->root . $file;
        if (! is_file($path) || filesize($path) !== $size) {
            log_message('error', '[ApkRelease] 發佈檔不存在或大小與設定不符:' . $file);

            return null;
        }

        return [
            'versionCode' => $code,
            'versionName' => (string) ($values['app2_version'] ?? ''),
            'file'        => $file,
            'filesize'    => $size,
            'sha256'      => $sha,
        ];
    }

    /** @param array<string, string> $values */
    private function save(array $values): void
    {
        $now = date('Y-m-d H:i:s');
        $this->db->transStart();
        foreach ($values as $key => $value) {
            if ($this->db->table('sys10')->where('sys1002', $key)->countAllResults() > 0) {
                $this->db->table('sys10')->where('sys1002', $key)->update(['sys1003' => $value, 'sys10z4' => $now]);
            } else {
                $this->db->table('sys10')->insert(['sys1002' => $key, 'sys1003' => $value, 'sys1004' => self::KEYS[$key], 'sys10z2' => $now]);
            }
        }
        $this->db->transComplete();

        if (! $this->db->transStatus()) {
            throw new \RuntimeException('版本設定寫入失敗');
        }
    }
}
