<?php

use App\Libraries\FlutterApi\ApkRelease;
use Tests\Support\FlutterApi\FlutterApiTestCase;

/**
 * @internal
 */
final class ApkReleaseTest extends FlutterApiTestCase
{
    private const FIXTURES = __DIR__ . '/../_support/FlutterApi/fixtures/';

    private string $root;
    private ApkRelease $release;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir() . '/apkrelease-' . bin2hex(random_bytes(4)) . '/';
        mkdir($this->root, 0755, true);
        $this->release = new ApkRelease($this->db, $this->root);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->root . ApkRelease::DIR . '*') ?: [] as $file) {
            unlink($file);
        }
        foreach (glob($this->root . '*.*') ?: [] as $file) {
            @unlink($file);
        }
        @unlink($this->root . 'not-an-apk');
        @unlink($this->root . 'data/evil.apk');
        @rmdir($this->root . ApkRelease::DIR);
        @rmdir($this->root . 'data');
        @rmdir($this->root);
        parent::tearDown();
    }

    private function settings(): array
    {
        $rows = $this->db->table('sys10')->select('sys1002, sys1003, sys1004')->like('sys1002', 'app2_', 'after')->get()->getResultArray();

        return array_column($rows, null, 'sys1002');
    }

    /** 內容與 patrol-7.apk 不同的另一份檔案(附加位元組) */
    private function variantOfPatrol7(): string
    {
        $path = $this->root . 'variant.apk';
        copy(self::FIXTURES . 'patrol-7.apk', $path);
        file_put_contents($path, 'extra', FILE_APPEND);

        return $path;
    }

    /** 建立只含一個 AndroidManifest.xml 條目的 zip */
    private function zipWithManifest(string $name, string $manifest): string
    {
        $path = $this->root . $name;
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
        $zip->addFromString('AndroidManifest.xml', $manifest);
        $zip->close();

        return $path;
    }

    public function testInspectReadsPackageAndVersion(): void
    {
        $this->assertSame(
            ['packageName' => 'tw.com.xinling.patrol', 'versionCode' => 7, 'versionName' => '1.2.3'],
            ApkRelease::inspect(self::FIXTURES . 'patrol-7.apk')
        );
        $this->assertSame('cn.com.duit.smartpatrol', ApkRelease::inspect(self::FIXTURES . 'legacy-2113.apk')['packageName']);
    }

    public function testInspectReturnsNullForNonApkOrMissingFile(): void
    {
        file_put_contents($this->root . 'not-an-apk', 'hello');

        $this->assertNull(ApkRelease::inspect($this->root . 'not-an-apk'));
        $this->assertNull(ApkRelease::inspect($this->root . 'missing.apk'));
    }

    public function testPublishCopiesWithServerNameAndStoresSettings(): void
    {
        $source = self::FIXTURES . 'patrol-7.apk';

        $result = $this->release->publish($source, ApkRelease::inspect($source));

        $expected = [
            'versionCode' => 7,
            'versionName' => '1.2.3',
            'file'        => 'data/app_v2/patrol-7.apk',
            'filesize'    => filesize($source),
            'sha256'      => hash_file('sha256', $source),
        ];
        $this->assertSame($expected, $result);
        $this->assertFileEquals($source, $this->root . 'data/app_v2/patrol-7.apk');

        $settings = $this->settings();
        $keys = array_keys($settings);
        sort($keys);
        $this->assertSame(['app2_download_url', 'app2_filesize', 'app2_sha256', 'app2_version', 'app2_version_num'], $keys);
        $this->assertSame('7', $settings['app2_version_num']['sys1003']);
        $this->assertSame('1.2.3', $settings['app2_version']['sys1003']);
        $this->assertSame('data/app_v2/patrol-7.apk', $settings['app2_download_url']['sys1003']);
        $this->assertSame((string) filesize($source), $settings['app2_filesize']['sys1003']);
        $this->assertSame(hash_file('sha256', $source), $settings['app2_sha256']['sys1003']);
        $this->assertNotSame('', $settings['app2_sha256']['sys1004']);
    }

    public function testPublishAgainUpdatesRowsWithoutDuplicates(): void
    {
        $source = self::FIXTURES . 'patrol-7.apk';
        $this->release->publish($source, ApkRelease::inspect($source));

        $this->release->publish($source, ['packageName' => ApkRelease::PACKAGE, 'versionCode' => 8, 'versionName' => '1.2.4']);

        $settings = $this->settings();
        $this->assertCount(5, $settings);
        $this->assertSame('8', $settings['app2_version_num']['sys1003']);
        $this->assertSame('data/app_v2/patrol-8.apk', $settings['app2_download_url']['sys1003']);
        $this->assertFileExists($this->root . 'data/app_v2/patrol-7.apk');
        $this->assertFileExists($this->root . 'data/app_v2/patrol-8.apk');
    }

    public function testPublishRejectsOtherPackageOrMissingVersion(): void
    {
        $legacy = self::FIXTURES . 'legacy-2113.apk';
        foreach ([
            ApkRelease::inspect($legacy),
            ['packageName' => ApkRelease::PACKAGE, 'versionCode' => 0, 'versionName' => '1.0'],
            ['packageName' => ApkRelease::PACKAGE, 'versionCode' => 3, 'versionName' => ' '],
        ] as $apk) {
            try {
                $this->release->publish($legacy, $apk);
                $this->fail('應拒絕:' . json_encode($apk));
            } catch (\InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
        $this->assertSame([], $this->settings());
        $this->assertDirectoryDoesNotExist($this->root . 'data/app_v2');
    }

    public function testCurrentReturnsPublishedRelease(): void
    {
        $source = self::FIXTURES . 'patrol-7.apk';
        $published = $this->release->publish($source, ApkRelease::inspect($source));

        $this->assertSame($published, $this->release->current());
    }

    public function testCurrentIsNullWhenNothingPublished(): void
    {
        $this->assertNull($this->release->current());
    }

    public function testCurrentIsNullWhenFileMissingOrSizeChanged(): void
    {
        $source = self::FIXTURES . 'patrol-7.apk';
        $this->release->publish($source, ApkRelease::inspect($source));
        $path = $this->root . 'data/app_v2/patrol-7.apk';

        file_put_contents($path, 'x', FILE_APPEND);
        clearstatcache();
        $this->assertNull($this->release->current());

        unlink($path);
        clearstatcache();
        $this->assertNull($this->release->current());
    }

    public function testCurrentIsNullWhenShaMalformed(): void
    {
        $source = self::FIXTURES . 'patrol-7.apk';
        $this->release->publish($source, ApkRelease::inspect($source));
        $this->db->table('sys10')->where('sys1002', 'app2_sha256')->update(['sys1003' => 'not-a-hash']);

        $this->assertNull($this->release->current());
    }

    public function testMentionsPackageDetectsFlutterApkOnly(): void
    {
        $this->assertTrue(ApkRelease::mentionsPackage(self::FIXTURES . 'patrol-7.apk'));
        $this->assertFalse(ApkRelease::mentionsPackage(self::FIXTURES . 'legacy-2113.apk'));
    }

    public function testMentionsPackageIsFalseForNonZipOrMissingFile(): void
    {
        file_put_contents($this->root . 'not-an-apk', 'tw.com.xinling.patrol but not a zip');

        $this->assertFalse(ApkRelease::mentionsPackage($this->root . 'not-an-apk'));
        $this->assertFalse(ApkRelease::mentionsPackage($this->root . 'missing.apk'));
    }

    public function testMentionsPackageIsFalseForZipWithoutManifest(): void
    {
        $path = $this->root . 'no-manifest.apk';
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
        $zip->addFromString('classes.dex', mb_convert_encoding('tw.com.xinling.patrol', 'UTF-16LE', 'UTF-8'));
        $zip->close();

        $this->assertFalse(ApkRelease::mentionsPackage($path));
    }

    public function testUnparsableManifestWithUtf16PackageIsInspectNullButMentioned(): void
    {
        $path = $this->zipWithManifest('broken-flutter.apk', mb_convert_encoding('xx tw.com.xinling.patrol yy', 'UTF-16LE', 'UTF-8'));

        $this->assertNull(ApkRelease::inspect($path));
        $this->assertTrue(ApkRelease::mentionsPackage($path));
    }

    public function testMentionsPackageAlsoMatchesPlainUtf8Manifest(): void
    {
        $path = $this->zipWithManifest('utf8-flutter.apk', 'xx tw.com.xinling.patrol yy');

        $this->assertTrue(ApkRelease::mentionsPackage($path));
    }

    public function testMentionsPackageIsFalseForUnrelatedBrokenManifest(): void
    {
        $path = $this->zipWithManifest('broken-legacy.apk', mb_convert_encoding('xx cn.com.duit.smartpatrol yy', 'UTF-16LE', 'UTF-8'));

        $this->assertNull(ApkRelease::inspect($path));
        $this->assertFalse(ApkRelease::mentionsPackage($path));
    }

    public function testPublishLeavesNoTmpFileOnSuccess(): void
    {
        $source = self::FIXTURES . 'patrol-7.apk';
        $this->release->publish($source, ApkRelease::inspect($source));

        $this->assertSame([$this->root . 'data/app_v2/patrol-7.apk'], glob($this->root . 'data/app_v2/*'));
    }

    public function testPublishRemovesTmpFileWhenSourceCannotBeCopied(): void
    {
        try {
            $this->release->publish($this->root . 'missing.apk', ['packageName' => ApkRelease::PACKAGE, 'versionCode' => 7, 'versionName' => '1.2.3']);
            $this->fail('來源檔不存在應丟例外');
        } catch (\RuntimeException $e) {
            $this->assertNotSame('', $e->getMessage());
        }

        $this->assertSame([], glob($this->root . 'data/app_v2/*') ?: []);
        $this->assertSame([], $this->settings());
    }

    public function testPublishRemovesTmpFileWhenRenameFails(): void
    {
        // 目標路徑已是目錄 → rename 失敗
        $blocker = $this->root . 'data/app_v2/patrol-7.apk';
        mkdir($blocker, 0755, true);

        try {
            $source = self::FIXTURES . 'patrol-7.apk';
            try {
                $this->release->publish($source, ApkRelease::inspect($source));
                $this->fail('rename 失敗應丟例外');
            } catch (\RuntimeException $e) {
                $this->assertNotSame('', $e->getMessage());
            }

            $this->assertSame([$blocker], glob($this->root . 'data/app_v2/*'));
            $this->assertSame([], $this->settings());
        } finally {
            rmdir($blocker);
        }
    }

    public function testPublishRejectsSameVersionCodeWithDifferentContent(): void
    {
        $source = self::FIXTURES . 'patrol-7.apk';
        $published = $this->release->publish($source, ApkRelease::inspect($source));
        $settingsBefore = $this->settings();

        try {
            $this->release->publish($this->variantOfPatrol7(), ['packageName' => ApkRelease::PACKAGE, 'versionCode' => 7, 'versionName' => '1.2.3']);
            $this->fail('相同版本號但內容不同應拒絕');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('versionCode', $e->getMessage());
        }

        $this->assertSame($settingsBefore, $this->settings());
        $this->assertFileEquals($source, $this->root . 'data/app_v2/patrol-7.apk');
        $this->assertSame($published, $this->release->current());
        $this->assertSame([$this->root . 'data/app_v2/patrol-7.apk'], glob($this->root . 'data/app_v2/*'));
    }

    public function testPublishRejectsLowerVersionCode(): void
    {
        $source = self::FIXTURES . 'patrol-7.apk';
        $published = $this->release->publish($source, ApkRelease::inspect($source));
        $settingsBefore = $this->settings();

        try {
            $this->release->publish($source, ['packageName' => ApkRelease::PACKAGE, 'versionCode' => 6, 'versionName' => '1.2.2']);
            $this->fail('版本號倒退應拒絕');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('7', $e->getMessage());
        }

        $this->assertSame($settingsBefore, $this->settings());
        $this->assertSame($published, $this->release->current());
        $this->assertFileDoesNotExist($this->root . 'data/app_v2/patrol-6.apk');
    }

    public function testPublishSameVersionCodeWithSameContentIsIdempotent(): void
    {
        $source = self::FIXTURES . 'patrol-7.apk';
        $first = $this->release->publish($source, ApkRelease::inspect($source));
        $current = $this->release->current();

        $second = $this->release->publish($source, ApkRelease::inspect($source));

        $this->assertSame($current, $second);
        $this->assertSame($first, $second);
        $this->assertSame($current, $this->release->current());
        $this->assertCount(5, $this->settings());
        $this->assertSame([$this->root . 'data/app_v2/patrol-7.apk'], glob($this->root . 'data/app_v2/*'));
    }

    public function testCurrentIsNullWhenDownloadUrlShapeIsUnexpected(): void
    {
        $source = self::FIXTURES . 'patrol-7.apk';
        $this->release->publish($source, ApkRelease::inspect($source));
        // 讓路徑穿越後的檔案真實存在且大小相符,確認擋下的是檔名形狀而不是檔案不存在
        copy($source, $this->root . 'data/evil.apk');

        foreach ([
            'data/app_v2/../../x.apk',
            'data/app_v2/../evil.apk',
            'data/app_v2/patrol-7.apk.bak',
            'data/app_v2/patrol-.apk',
            "data/app_v2/patrol-7.apk\n",
            'data/app/patrol-7.apk',
        ] as $url) {
            $this->db->table('sys10')->where('sys1002', 'app2_download_url')->update(['sys1003' => $url]);
            $this->assertNull($this->release->current(), $url);
        }

        $this->db->table('sys10')->where('sys1002', 'app2_download_url')->update(['sys1003' => 'data/app_v2/patrol-7.apk']);
        $this->assertNotNull($this->release->current());
    }

    public function testParsedOtherPackageThatStillMentionsFlutterPackageIsDetected(): void
    {
        // 解析得到舊版套件名(inspect 不為 null),但 manifest 原始位元組仍含 Flutter 套件名:
        // SystemSetting 用 (parsed package !== PACKAGE && mentionsPackage) 擋下這種檔案
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open(self::FIXTURES . 'legacy-2113.apk'));
        $manifest = $zip->getFromName('AndroidManifest.xml');
        $zip->close();
        $path = $this->zipWithManifest('legacy-mentions-flutter.apk', $manifest . "\0\0" . mb_convert_encoding(ApkRelease::PACKAGE, 'UTF-16LE', 'UTF-8'));

        $this->assertSame('cn.com.duit.smartpatrol', ApkRelease::inspect($path)['packageName']);
        $this->assertTrue(ApkRelease::mentionsPackage($path));
    }

    public function testPublishThrowsRuntimeErrorWhenSourceCannotBeHashedForSameVersion(): void
    {
        $source = self::FIXTURES . 'patrol-7.apk';
        $published = $this->release->publish($source, ApkRelease::inspect($source));
        $settingsBefore = $this->settings();

        try {
            // 同版本號但來源檔讀不到 → 算不出 SHA-256,不能當成「內容不同」
            $this->release->publish($this->root . 'missing.apk', ['packageName' => ApkRelease::PACKAGE, 'versionCode' => 7, 'versionName' => '1.2.3']);
            $this->fail('無法計算 SHA-256 應丟例外');
        } catch (\InvalidArgumentException $e) {
            $this->fail('不應被當成內容不同:' . $e->getMessage());
        } catch (\RuntimeException $e) {
            $this->assertSame('無法計算 APK 的 SHA-256', $e->getMessage());
        }

        $this->assertSame($settingsBefore, $this->settings());
        $this->assertSame($published, $this->release->current());
        $this->assertFileEquals($source, $this->root . 'data/app_v2/patrol-7.apk');
    }
}
