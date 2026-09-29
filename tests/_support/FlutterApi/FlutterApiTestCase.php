<?php

namespace Tests\Support\FlutterApi;

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Database;

/**
 * Flutter API 測試基底:SQLite 記憶體庫 + App migration(api01)+ 舊版資料表。
 * 安全閘:資料庫設定不是 tests 群組的 SQLite :memory: 就在碰資料庫前中止。
 */
abstract class FlutterApiTestCase extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate = true;
    protected $migrateOnce = false;
    protected $refresh = true;
    protected $namespace = 'App';

    protected Fixtures $fx;

    protected function setUp(): void
    {
        $config = config(Database::class);
        $group = $config->{$config->defaultGroup} ?? [];
        if ($config->defaultGroup !== 'tests' || ($group['DBDriver'] ?? '') !== 'SQLite3' || ($group['database'] ?? '') !== ':memory:') {
            $this->fail('FlutterApi 測試只允許在 SQLite :memory: 的 tests 群組執行');
        }

        parent::setUp();

        LegacySchema::create(Database::forge('tests'));
        $this->fx = new Fixtures($this->db);
    }
}
