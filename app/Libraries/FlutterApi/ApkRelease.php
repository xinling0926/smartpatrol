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
     * APK 的 AndroidManifest.xml 內容是否含有 Flutter 版套件名(不需完整解析 binary XML)。
     *
     * 用來避免 inspect() 解析失敗時,Flutter 版 APK 被當成舊版 APK 處理。搜尋 binary XML 字串池的
     * UTF-16LE 編碼,以及原樣 UTF-8 字串;無法開啟、沒有 manifest 或任何例外一律回 false。
     */
    public static function mentionsPackage(string $path): bool
    {
        if (! is_file($path)) {
            return false;
        }

        try {
            $zip = new \ZipArchive();
            if ($zip->open($path) !== true) {
                return false;
            }

            try {
                $manifest = $zip->getFromName('AndroidManifest.xml');
            } finally {
                $zip->close();
            }
            if (! is_string($manifest) || $manifest === '') {
                return false;
            }

            // 套件名皆為 ASCII,UTF-16LE 即每個字元後接一個 NUL
            $utf16 = implode("\0", str_split(self::PACKAGE)) . "\0";

            return strpos($manifest, $utf16) !== false || strpos($manifest, self::PACKAGE) !== false;
        } catch (\Throwable $e) {
            return false;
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

        // 版本號不可倒退;同號只允許相同內容(冪等重送),不可換掉已發佈的檔案
        $current = $this->current();
        if ($current !== null) {
            if ($code < $current['versionCode']) {
                throw new \InvalidArgumentException('版本號不可小於目前發佈的版本(' . $current['versionCode'] . ')');
            }
            if ($code === $current['versionCode']) {
                $sourceSha = @hash_file('sha256', $sourcePath);
                if (! is_string($sourceSha) || $sourceSha === '') {
                    throw new \RuntimeException('無法計算 APK 的 SHA-256');
                }
                if (! hash_equals($current['sha256'], $sourceSha)) {
                    throw new \InvalidArgumentException('相同版本號的內容不同,請提高 versionCode');
                }
            }
        }

        $dir = $this->root . self::DIR;
        if (! is_dir($dir) && ! mkdir($dir, 0755, true) && ! is_dir($dir)) {
            throw new \RuntimeException('無法建立目錄 ' . self::DIR);
        }
        $file = self::DIR . "patrol-{$code}.apk";
        $tmp = $this->root . $file . '.tmp';
        // 先寫暫存檔再 rename,避免下載端讀到寫到一半的檔案;任何失敗都清掉暫存檔
        if (! @copy($sourcePath, $tmp)) {
            @unlink($tmp);

            throw new \RuntimeException('APK 儲存失敗');
        }
        if (! @rename($tmp, $this->root . $file)) {
            @unlink($tmp);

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

        // 只接受 publish() 產生的檔名形狀,避免設定被改成路徑穿越或其他位置的檔案
        if (preg_match('#^' . preg_quote(self::DIR, '#') . 'patrol-\d+\.apk$#D', $file) !== 1) {
            log_message('error', '[ApkRelease] 發佈檔路徑格式不符:' . $file);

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
