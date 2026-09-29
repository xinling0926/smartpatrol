<?php

namespace Tests\Support\FlutterApi;

use CodeIgniter\Database\BaseConnection;

/**
 * Flutter API 測試資料。
 *
 * 標準世界(world):
 * - 企業 1(啟用)、2(啟用)、3(停用)
 * - 部門:10 廠務部 ← 11 一課 ← 13 一組;12 行政部(以上企業 1);20(企業 2);30(企業 3)
 * - 使用者(密碼皆為 PASS,雜湊 sha1(鹽+密碼)):1 alice(部門 11)、2 bob(12)、3 carol(20,企業 2)、
 *   4 dave(11,停用)、5 eve(11,AD 帳號)
 * - 設備:5 啟用不限部門、6 啟用限定部門 10、7 待啟用、8 停用、9 企業 2、10 停用企業 3
 */
final class Fixtures
{
    public const PASS = 'secret1';
    public const OLD = '2026-01-01 00:00:00';
    public const DEV5 = 'abcdef0123456789';
    public const DEV6 = '0123456789abcdef';
    public const DEV7 = '1111111111111111';
    public const DEV8 = '2222222222222222';
    public const DEV9 = '3333333333333333';
    public const DEV10 = '4444444444444444';

    public function __construct(private BaseConnection $db)
    {
    }

    public function insert(string $table, array $row): void
    {
        $this->db->table($table)->insert($row);
    }

    public function world(): void
    {
        foreach ([[1, 1], [2, 1], [3, 0]] as [$id, $enabled]) {
            $this->insert('ent01', [
                'ent0101' => $id, 'ent0102' => "E{$id}", 'ent0103' => "企業{$id}",
                'ent0104' => $enabled, 'ent01z2' => self::OLD,
            ]);
        }
        foreach ([[10, 1, 0, '廠務部'], [11, 1, 10, '一課'], [13, 1, 11, '一組'], [12, 1, 0, '行政部'], [20, 2, 0, '他廠'], [30, 3, 0, '停用廠']] as [$id, $ent, $parent, $name]) {
            $this->insert('ent10', [
                'ent1001' => $id, 'ent1002' => $ent, 'ent1004' => $name, 'ent1005' => $parent,
                'ent1007' => 1, 'ent10z2' => self::OLD,
            ]);
        }
        $this->user(1, 'alice', '11');
        $this->user(2, 'bob', '12');
        $this->user(3, 'carol', '20');
        $this->user(4, 'dave', '11', ['sys0108' => 0]);
        $this->user(5, 'eve', '11', ['sys0121' => 1]);
        $this->device(5, 1, 0, self::DEV5, 1);
        $this->device(6, 1, 10, self::DEV6, 1);
        $this->device(7, 1, 0, self::DEV7, 0);
        $this->device(8, 1, 0, self::DEV8, 2);
        $this->device(9, 2, 0, self::DEV9, 1);
        $this->device(10, 3, 0, self::DEV10, 1);
    }

    public function user(int $id, string $name, string $dept, array $extra = []): void
    {
        $salt = "salt{$id}";
        $this->insert('sys01', array_merge([
            'sys0101' => $id, 'sys0102' => $name, 'sys0103' => strtoupper($name),
            'sys0105' => sha1($salt . self::PASS), 'sys0106' => $salt, 'sys0108' => 1, 'sys0110' => $dept,
            'sys0114' => 'reset-secret', 'sys0116' => 'remember-secret', 'sys0121' => 0, 'sys01z2' => self::OLD,
        ], $extra));
    }

    public function device(int $id, int $ent, int $dept, string $secret, int $status): void
    {
        $this->insert('dev01', [
            'dev0101' => $id, 'dev0102' => $ent, 'dev0103' => $dept, 'dev0104' => "D{$id}",
            'dev0105' => $secret, 'dev0106' => $status, 'dev0113' => '{"model":"x"}', 'dev01z2' => self::OLD,
        ]);
    }

    public function form(int $id, int $dept, int $status, string $z2, ?string $z4 = null): void
    {
        $this->insert('fmd01', [
            'fmd0101' => $id, 'fmd0102' => $dept, 'fmd0104' => "表單{$id}", 'fmd0105' => 1, 'fmd0107' => 1,
            'fmd0108' => $status, 'fmd0110' => 0, 'fmd01z2' => $z2, 'fmd01z4' => $z4,
        ]);
    }

    /** fmd02~fmd09 各一列;主鍵 = 表單 id * 10 + 子表序號(fmd02→2 … fmd09→9)。 */
    public function children(int $formId, string $z2, ?string $z4 = null): void
    {
        foreach (range(2, 9) as $n) {
            $t = sprintf('fmd%02d', $n);
            $this->insert($t, ["{$t}01" => $formId * 10 + $n, "{$t}02" => $formId, "{$t}z2" => $z2, "{$t}z4" => $z4]);
        }
    }
}
