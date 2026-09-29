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
        @unlink($this->root . 'not-an-apk');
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
}
