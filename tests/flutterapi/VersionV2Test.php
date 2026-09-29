<?php

use App\Libraries\FlutterApi\ApkRelease;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\FlutterApi\FlutterApiTestCase;

/**
 * @internal
 */
final class VersionV2Test extends FlutterApiTestCase
{
    use FeatureTestTrait;

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir() . '/versionv2-' . bin2hex(random_bytes(4)) . '/';
        mkdir($this->root, 0755, true);
        config('FlutterApi')->releaseRoot = $this->root;
    }

    protected function tearDown(): void
    {
        foreach (glob($this->root . ApkRelease::DIR . '*') ?: [] as $file) {
            unlink($file);
        }
        @rmdir($this->root . ApkRelease::DIR);
        @rmdir($this->root . 'data');
        @rmdir($this->root);
        parent::tearDown();
    }

    private function versionV2(array $params = []): array
    {
        $result = $this->post('webapi/versionV2', $params);
        $result->assertStatus(200);
        $this->assertStringStartsWith('application/json', $result->response()->getHeaderLine('Content-Type'));

        return json_decode($result->response()->getBody(), true);
    }

    public function testNothingPublishedMeansVersionCodeZero(): void
    {
        $this->assertSame(['status' => 'success', 'info' => '', 'versionCode' => 0], $this->versionV2());
    }

    public function testReturnsPublishedReleaseAnonymously(): void
    {
        $source = __DIR__ . '/../_support/FlutterApi/fixtures/patrol-7.apk';
        (new ApkRelease($this->db, $this->root))->publish($source, ApkRelease::inspect($source));

        $this->assertSame([
            'status'      => 'success',
            'info'        => '',
            'package'     => 'tw.com.xinling.patrol',
            'versionCode' => 7,
            'versionName' => '1.2.3',
            'file'        => 'data/app_v2/patrol-7.apk',
            'filesize'    => filesize($source),
            'sha256'      => hash_file('sha256', $source),
        ], $this->versionV2(['dev0101' => '5', 'dev0105' => 'whatever']));
    }
}
