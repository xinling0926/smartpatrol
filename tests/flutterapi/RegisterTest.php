<?php

use CodeIgniter\Test\FeatureTestTrait;
use Config\Database;
use Tests\Support\FlutterApi\Fixtures;
use Tests\Support\FlutterApi\FlutterApiTestCase;
use Tests\Support\FlutterApi\LegacySchema;

/**
 * webapi/register(舊版 Java 與 Flutter 版 App 共用的註冊端點)。
 *
 * @internal
 */
final class RegisterTest extends FlutterApiTestCase
{
    use FeatureTestTrait;

    private string $prefix;

    protected function setUp(): void
    {
        parent::setUp();

        // Webapi 用原生 SQL(不加表前綴),本測試期間連線改成無前綴(同正式庫),在無前綴的表上重建舊版資料表
        $this->prefix = $this->db->DBPrefix;
        $this->db->setPrefix('');
        LegacySchema::create(Database::forge('tests'));

        // Webapi 繼承 BaseController,initController 會查 sys04 頁面資訊;欄位取 Sys04Model 用到的(查無資料即可)
        $forge = Database::forge('tests');
        $forge->dropTable('sys04', true);
        $fields = ['sys0401' => ['type' => 'INTEGER', 'auto_increment' => true]];
        foreach (range(2, 12) as $n) {
            $fields[sprintf('sys04%02d', $n)] = ['type' => 'TEXT', 'null' => true];
        }
        $forge->addField($fields)->addKey('sys0401', true)->createTable('sys04');

        $this->fx->world();
    }

    protected function tearDown(): void
    {
        $this->db->setPrefix($this->prefix);
        parent::tearDown();
    }

    private function setLogo(?string $ent0105): void
    {
        $this->db->table('ent01')->where('ent0101', 1)->update(['ent0105' => $ent0105]);
    }

    private function register(): array
    {
        $result = $this->post('webapi/register', ['ent0102' => 'E1', 'dev0105' => Fixtures::DEV5, 'version' => '4']);
        $result->assertStatus(200);

        return json_decode($result->response()->getBody(), true);
    }

    public function testLogoSetReturnsBaseUrlOfLogo(): void
    {
        $this->setLogo('logo.png');

        $json = $this->register();

        $this->assertSame('success', $json['status']);
        $this->assertSame(base_url('logo.png'), $json['ent0105']);
        $this->assertSame('logo.png', $json['ent01']['ent0105']);
    }

    /** 2026-11-30 示範環境:企業沒設 logo(ent0105 為 NULL)時 base_url(NULL) 丟 TypeError,註冊回 HTTP 500。 */
    public function testNullLogoStillRegistersWithEmptyLogoUrl(): void
    {
        $this->setLogo(null);

        $json = $this->register();

        $this->assertSame('success', $json['status']);
        $this->assertSame('', $json['ent0105']);
        $this->assertNull($json['ent01']['ent0105']);
    }

    public function testEmptyLogoReturnsEmptyLogoUrl(): void
    {
        $this->setLogo('');

        $json = $this->register();

        $this->assertSame('success', $json['status']);
        $this->assertSame('', $json['ent0105']);
    }
}
