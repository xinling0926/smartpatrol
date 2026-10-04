<?php

use App\Libraries\FlutterApi\ApiToken;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\FlutterApi\Fixtures;
use Tests\Support\FlutterApi\FlutterApiTestCase;

/**
 * @internal
 */
final class SyncDeltaTest extends FlutterApiTestCase
{
    use FeatureTestTrait;

    private const TABLES = [
        'sys01', 'ent01', 'ent10', 'dev01', 'dev03', 'tag01', 'tag10',
        'fmd01', 'fmd02', 'fmd03', 'fmd04', 'fmd05', 'fmd06', 'fmd07', 'fmd08', 'fmd09', 'fmd10',
    ];

    /** 伺服器下發的表(順序同 SyncDelta::TABLES) */
    private const SERVER_TABLES = [
        'sys01', 'ent01', 'ent10', 'dev01', 'dev03',
        'fmd01', 'fmd02', 'fmd03', 'fmd04', 'fmd05', 'fmd06', 'fmd07', 'fmd08', 'fmd09', 'fmd10',
    ];

    private const FORM_TABLES = ['fmd01', 'fmd02', 'fmd03', 'fmd04', 'fmd05', 'fmd06', 'fmd07', 'fmd08', 'fmd09'];

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        config('FlutterApi')->syncMessageDays = 36500;
        $this->fx->world();

        // 表單:100 部門10 啟用;101 部門12 啟用(03-01 commit,子表仍是 01-10);102 部門11 已被取代;
        //       103 部門10 草稿;104 部門20(企業 2)
        $this->fx->form(100, 10, 2, '2026-02-01 00:00:00');
        $this->fx->children(100, '2026-02-01 00:00:00');
        $this->fx->form(101, 12, 2, '2026-01-10 00:00:00', '2026-03-01 00:00:00');
        $this->fx->children(101, '2026-01-10 00:00:00');
        $this->fx->form(102, 11, 3, '2026-02-02 00:00:00');
        $this->fx->children(102, '2026-02-02 00:00:00');
        $this->fx->form(103, 10, 1, '2026-02-03 00:00:00');
        $this->fx->form(104, 20, 2, '2026-02-04 00:00:00');
        $this->fx->children(104, '2026-02-04 00:00:00');

        foreach ([[1, 1, 1], [2, 1, 0], [3, 2, 1]] as [$id, $ent, $enabled]) {
            $this->fx->insert('fmd10', ['fmd1001' => $id, 'fmd1002' => "n{$id}", 'fmd1010' => $enabled, 'fmd1012' => $ent, 'fmd10z2' => Fixtures::OLD]);
        }
        // 訊息:1 企業1廣播、2 給 dev5、3 給 dev6、4 企業2廣播
        foreach ([[1, 0, 1], [2, 5, 1], [3, 6, 1], [4, 0, 2]] as [$id, $to, $ent]) {
            $this->fx->insert('dev03', ['dev0301' => $id, 'dev0302' => $to, 'dev0305' => "m{$id}", 'dev0310' => $ent, 'dev03z2' => Fixtures::OLD]);
        }

        $this->token = (new ApiToken($this->db))->issue(1, 5);
    }

    /**
     * @param array<string, string> $ts     各表時間戳(未給 = 空字串 = 全量)
     * @param array<string, string> $params 覆寫共通參數
     */
    private function sync(array $ts = [], array $params = [], ?string $token = null): array
    {
        $body = array_merge(['sys0101' => '1', 'dev0101' => '5', 'dev0105' => Fixtures::DEV5, 'version' => '4.0.0'], $params);
        foreach (self::TABLES as $table) {
            $body["{$table}z4"] = $ts[$table] ?? '';
        }

        $result = $this->withHeaders(['Authorization' => 'Bearer ' . ($token ?? $this->token)])->post('webapi/syncdelta', $body);
        $result->assertStatus(200);

        return json_decode($result->response()->getBody(), true);
    }

    /** @return list<int> 該表回傳列的主鍵(排序後) */
    private static function ids(array $json, string $table): array
    {
        $ids = array_map(static fn (array $row): int => (int) $row["{$table}01"], $json[$table] ?? []);
        sort($ids);

        return $ids;
    }

    private static function allTs(string $ts): array
    {
        return array_fill_keys(self::TABLES, $ts);
    }

    /** @return array<string, string> fmd02~fmd09 都是 $ts */
    private static function childTs(string $ts): array
    {
        $out = [];
        foreach (range(2, 9) as $n) {
            $out[sprintf('fmd%02d', $n)] = $ts;
        }

        return $out;
    }

    public function testInvalidTokenOrDeviceMismatch(): void
    {
        $invalid = ['status' => 'error', 'info' => 'token 失效'];

        $this->assertSame($invalid, $this->sync([], [], str_repeat('a', 64)));
        $this->assertSame($invalid, $this->sync([], [], ''));
        $this->assertSame($invalid, $this->sync([], ['dev0105' => 'wrong']));
        $this->assertSame($invalid, $this->sync([], [], (new ApiToken($this->db))->issue(1, 6)));
    }

    public function testTokenRejectedAfterDeviceOrUserDisabled(): void
    {
        $this->db->table('dev01')->where('dev0101', 5)->update(['dev0106' => 2]);
        $this->assertSame('token 失效', $this->sync()['info']);

        $this->db->table('dev01')->where('dev0101', 5)->update(['dev0106' => 1]);
        $this->db->table('sys01')->where('sys0101', 1)->update(['sys0108' => 0]);
        $this->assertSame('token 失效', $this->sync()['info']);
    }

    public function testTokenFromLoginV2Works(): void
    {
        $login = json_decode($this->post('webapi/loginV2', [
            'user' => 'alice', 'pass' => Fixtures::PASS, 'dev0101' => '5', 'dev0105' => Fixtures::DEV5,
        ])->response()->getBody(), true);

        $this->assertSame('success', $this->sync([], [], $login['token'])['status']);
        $this->assertSame('token 失效', $this->sync()['info']);
    }

    public function testFullSyncScope(): void
    {
        $json = $this->sync();

        $this->assertSame('success', $json['status']);
        $this->assertSame([1, 2, 4, 5], self::ids($json, 'sys01'));
        $this->assertSame([1], self::ids($json, 'ent01'));
        $this->assertSame([10, 11, 12, 13], self::ids($json, 'ent10'));
        $this->assertSame([5], self::ids($json, 'dev01'));
        $this->assertSame([1, 2], self::ids($json, 'dev03'));
        $this->assertSame([100, 101, 102], self::ids($json, 'fmd01'));
        foreach (range(2, 9) as $n) {
            $this->assertSame([1000 + $n, 1010 + $n], self::ids($json, sprintf('fmd%02d', $n)));
        }
        $this->assertSame([1, 2], self::ids($json, 'fmd10'));
        $this->assertArrayNotHasKey('tag01', $json);
        $this->assertArrayNotHasKey('tag10', $json);
        $this->assertArrayNotHasKey('more', $json);
    }

    public function testSensitiveColumnsAreNotSent(): void
    {
        $json = $this->sync();

        $alice = array_values(array_filter($json['sys01'], static fn (array $r): bool => (int) $r['sys0101'] === 1))[0];
        $this->assertSame(sha1('salt1' . Fixtures::PASS), $alice['sys0105']);
        $this->assertSame('salt1', $alice['sys0106']);
        foreach (['sys0109', 'sys0112', 'sys0113', 'sys0114', 'sys0115', 'sys0116', 'sys0118', 'sys0119', 'sys0120'] as $column) {
            $this->assertArrayNotHasKey($column, $alice);
        }
        $this->assertArrayNotHasKey('dev0113', $json['dev01'][0]);
    }

    public function testZ4FallsBackToZ2(): void
    {
        $json = $this->sync();

        $form100 = array_values(array_filter($json['fmd01'], static fn (array $r): bool => (int) $r['fmd0101'] === 100))[0];
        $this->assertSame('2026-02-01 00:00:00', $form100['fmd01z4']);
        $this->assertSame(Fixtures::OLD, $json['ent01'][0]['ent01z4']);
        $this->assertSame(Fixtures::OLD, $json['sys01'][0]['sys01z4']);
    }

    public function testNothingNewReturnsOnlyStatus(): void
    {
        $this->assertSame(['status' => 'success'], $this->sync(self::allTs('2026-12-31 00:00:00')));
    }

    public function testChangedFormResendsAllItsChildren(): void
    {
        $json = $this->sync(self::allTs('2026-02-15 00:00:00'));

        $this->assertSame([101], self::ids($json, 'fmd01'));
        $this->assertSame([1012], self::ids($json, 'fmd02'));
        $this->assertSame([1019], self::ids($json, 'fmd09'));
        $this->assertArrayNotHasKey('sys01', $json);
        $this->assertArrayNotHasKey('dev01', $json);
    }

    public function testChildChangedOnItsOwnIsSent(): void
    {
        // 例:另一台設備以 regtags 登錄 NFC,更新 fmd09z4;表單本身沒變
        $this->db->table('fmd09')->where('fmd0901', 1009)->update(['fmd09z4' => '2026-04-01 00:00:00']);

        $json = $this->sync(self::allTs('2026-03-15 00:00:00'));

        $this->assertSame([1009], self::ids($json, 'fmd09'));
        $this->assertArrayNotHasKey('fmd01', $json);
        $this->assertArrayNotHasKey('fmd02', $json);
    }

    public function testOwnChangedChildOfInactiveOrForeignFormIsNotSent(): void
    {
        $this->db->table('fmd09')->whereIn('fmd0901', [1029, 1049])->update(['fmd09z4' => '2026-04-01 00:00:00']);

        $this->assertSame(['status' => 'success'], $this->sync(self::allTs('2026-03-15 00:00:00')));
    }

    public function testDepartmentRestrictedDevice(): void
    {
        $token = (new ApiToken($this->db))->issue(1, 6);

        $json = $this->sync([], ['dev0101' => '6', 'dev0105' => Fixtures::DEV6], $token);

        $this->assertSame([100, 102], self::ids($json, 'fmd01'));
        $this->assertSame([1002], self::ids($json, 'fmd02'));
        $this->assertSame([1, 2, 4, 5], self::ids($json, 'sys01'));
        $this->assertSame([10, 11, 12, 13], self::ids($json, 'ent10'));
        $this->assertSame([6], self::ids($json, 'dev01'));
        $this->assertSame([1, 3], self::ids($json, 'dev03'));
    }

    public function testMalformedTimestampsMeanFullSync(): void
    {
        $ts = self::allTs("2026-01-01' OR '1'='1");
        $ts['fmd01'] = 'null';

        $json = $this->sync($ts);

        $this->assertSame([100, 101, 102], self::ids($json, 'fmd01'));
        $this->assertSame([1, 2, 4, 5], self::ids($json, 'sys01'));
    }

    public function testRowBudgetTruncatesAtZ4BoundaryAndResumes(): void
    {
        // 生效 z4:100=02-01、102=02-02、101=03-01;每張啟用表單 = 1 + 8 子列
        config('FlutterApi')->syncMaxRows = 1;

        $first = $this->sync();
        $this->assertSame([100], self::ids($first, 'fmd01'));
        $this->assertSame([1002], self::ids($first, 'fmd02'));
        $this->assertTrue($first['more']);

        $second = $this->sync(['fmd01' => '2026-02-01 00:00:00', 'dev01' => Fixtures::OLD] + self::childTs('2026-02-01 00:00:00'));
        $this->assertSame([102], self::ids($second, 'fmd01'));
        $this->assertTrue($second['more']);

        $third = $this->sync(['fmd01' => '2026-02-02 00:00:00', 'dev01' => Fixtures::OLD] + self::childTs('2026-02-01 00:00:00'));
        $this->assertSame([101], self::ids($third, 'fmd01'));
        $this->assertSame([1012], self::ids($third, 'fmd02'));
        $this->assertArrayNotHasKey('more', $third);
    }

    public function testFormsWithoutTimestampsAreNeverTheWholePage(): void
    {
        // 原生 insert 的表單:z2/z4 皆 NULL,排序在最前
        $this->db->table('fmd01')->where('fmd0101', 100)->update(['fmd01z2' => null, 'fmd01z4' => null]);
        config('FlutterApi')->syncMaxRows = 1;

        $json = $this->sync();

        // NULL 群之後至少再帶一個有時間戳的表單,client 的 max(fmd01z4) 才會前進
        $this->assertSame([100, 102], self::ids($json, 'fmd01'));
        $this->assertTrue($json['more']);
    }

    public function testFormsSharingBoundaryZ4AreNeverSplit(): void
    {
        $this->fx->form(105, 10, 2, '2026-02-01 00:00:00');
        config('FlutterApi')->syncMaxRows = 1;

        $json = $this->sync();

        $this->assertSame([100, 105], self::ids($json, 'fmd01'));
        $this->assertTrue($json['more']);
    }

    public function testEmptyChildTimestampMeansFullForThatTable(): void
    {
        $ts = self::allTs('2026-12-31 00:00:00');
        $ts['fmd05'] = '';

        $json = $this->sync($ts);

        $this->assertSame(['status', 'fmd05', 'reset'], array_keys($json));
        $this->assertSame([1005, 1015], self::ids($json, 'fmd05'));
        $this->assertSame(['fmd05'], $json['reset']);
    }

    public function testLateUploadedChildWithOlderDeviceTimeIsStillSent(): void
    {
        // regtags 以裝置時間寫 fmd09z4:離線晚上傳,時間戳早於 client 目前的 max(仍在 30 天內)
        $this->db->table('fmd09')->where('fmd0901', 1009)->update(['fmd09z4' => date('Y-m-d H:i:s', time() - 5 * 86400)]);

        $json = $this->sync(self::allTs(date('Y-m-d H:i:s', time() - 86400)));

        $this->assertSame([1009], self::ids($json, 'fmd09'));
    }

    public function testRecentlyClonedChildrenAreNotResentAsOwnChanges(): void
    {
        // 複製產生的子表只有 z2:即使很新也只隨表單送出,不當作子表自身異動
        $this->db->table('fmd02')->where('fmd0201', 1002)->update(['fmd02z2' => date('Y-m-d H:i:s', time() - 3600)]);

        $this->assertSame(['status' => 'success'], $this->sync(self::allTs(date('Y-m-d H:i:s', time() - 60))));
    }

    public function testRowsWrittenInTheLastSecondsWaitForNextSync(): void
    {
        $this->fx->insert('fmd10', ['fmd1001' => 9, 'fmd1002' => 'n9', 'fmd1010' => 1, 'fmd1012' => 1, 'fmd10z2' => date('Y-m-d H:i:s')]);
        $this->assertSame([1, 2], self::ids($this->sync(), 'fmd10'));

        $this->db->table('fmd10')->where('fmd1001', 9)->update(['fmd10z2' => date('Y-m-d H:i:s', time() - 10)]);
        $this->assertSame([1, 2, 9], self::ids($this->sync(), 'fmd10'));
    }

    public function testRowsWithoutTimestampsAreIncludedInFullSync(): void
    {
        $this->db->table('dev01')->where('dev0101', 5)->update(['dev01z2' => null]);

        $json = $this->sync();

        $this->assertSame([5], self::ids($json, 'dev01'));
        $this->assertNull($json['dev01'][0]['dev01z4']);
    }

    public function testEffectiveTimestampIsLaterOfZ2AndZ4(): void
    {
        $this->db->table('fmd01')->where('fmd0101', 100)->update(['fmd01z4' => '2026-01-05 00:00:00']);

        $json = $this->sync();

        $form100 = array_values(array_filter($json['fmd01'], static fn (array $r): bool => (int) $r['fmd0101'] === 100))[0];
        $this->assertSame('2026-02-01 00:00:00', $form100['fmd01z4']);
    }

    public function testFullSyncAsksClientToResetEveryTable(): void
    {
        $this->assertSame(self::SERVER_TABLES, $this->sync()['reset']);
    }

    public function testResetListsOnlyTablesSentInFull(): void
    {
        $ts = self::allTs('2026-12-31 00:00:00');
        $ts['fmd05'] = '';
        $ts['sys01'] = 'garbage';

        $this->assertSame(['sys01', 'fmd05'], $this->sync($ts)['reset']);
    }

    public function testIncrementalSyncHasNoReset(): void
    {
        $this->assertArrayNotHasKey('reset', $this->sync(self::allTs('2026-03-15 00:00:00')));
    }

    public function testDeviceChangeForcesPaginatedFullResyncWithReset(): void
    {
        config('FlutterApi')->syncMaxRows = 1;
        $token = (new ApiToken($this->db))->issue(1, 6);
        $params = ['dev0101' => '6', 'dev0105' => Fixtures::DEV6];
        // 管理者把設備 6 改成不限部門
        $this->db->table('dev01')->where('dev0101', 6)->update(['dev0103' => 0, 'dev01z4' => '2026-04-01 00:00:00']);

        $first = $this->sync(self::allTs('2026-03-15 00:00:00'), $params, $token);

        $this->assertSame(self::SERVER_TABLES, $first['reset']);
        $this->assertSame([6], self::ids($first, 'dev01'));
        $this->assertSame([1, 2, 4, 5], self::ids($first, 'sys01'));
        $this->assertSame([10, 11, 12, 13], self::ids($first, 'ent10'));
        // client 本地已有表單也照常分頁:client 先清表,續拉水位由這批的邊界決定
        $this->assertSame([100], self::ids($first, 'fmd01'));
        $this->assertSame([1002], self::ids($first, 'fmd02'));
        $this->assertTrue($first['more']);

        // client 套用第一批後的水位:dev01 = 生效時間、表單 = 這批邊界
        $ts = self::allTs('2026-03-15 00:00:00');
        $ts['dev01'] = '2026-04-01 00:00:00';
        $ts['fmd01'] = '2026-02-01 00:00:00';
        $second = $this->sync(array_merge($ts, self::childTs('2026-02-01 00:00:00')), $params, $token);
        $this->assertArrayNotHasKey('reset', $second);
        $this->assertSame([102], self::ids($second, 'fmd01'));
        $this->assertTrue($second['more']);

        $ts['fmd01'] = '2026-02-02 00:00:00';
        $third = $this->sync(array_merge($ts, self::childTs('2026-02-01 00:00:00')), $params, $token);
        $this->assertSame([101], self::ids($third, 'fmd01'));
        $this->assertSame([1012], self::ids($third, 'fmd02'));
        $this->assertArrayNotHasKey('more', $third);
    }

    public function testDepartmentTreeChangeResendsFormsToRestrictedDevice(): void
    {
        $token = (new ApiToken($this->db))->issue(1, 6);
        // 部門 12 搬到 11 底下 → 進入設備 6(限定部門 10)的範圍
        $this->db->table('ent10')->where('ent1001', 12)->update(['ent1005' => 11, 'ent10z4' => '2026-04-01 00:00:00']);

        $json = $this->sync(self::allTs('2026-03-15 00:00:00'), ['dev0101' => '6', 'dev0105' => Fixtures::DEV6], $token);

        $this->assertSame([12], self::ids($json, 'ent10'));
        $this->assertSame([100, 101, 102], self::ids($json, 'fmd01'));
        $this->assertSame([1002, 1012], self::ids($json, 'fmd02'));
        $this->assertArrayNotHasKey('sys01', $json);
        $this->assertSame(self::FORM_TABLES, $json['reset']);
    }

    public function testDepartmentTreeChangeDoesNotResetUnrestrictedDevice(): void
    {
        $this->db->table('ent10')->where('ent1001', 12)->update(['ent1005' => 11, 'ent10z4' => '2026-04-01 00:00:00']);

        $json = $this->sync(self::allTs('2026-03-15 00:00:00'));

        $this->assertSame(['status', 'ent10'], array_keys($json));
    }

    public function testDepartmentChangeOutsideScopeDoesNotResetRestrictedDevice(): void
    {
        $token = (new ApiToken($this->db))->issue(1, 6);
        // 部門 12 不在設備 6(限定部門 10)的範圍內,只是改名
        $this->db->table('ent10')->where('ent1001', 12)->update(['ent1004' => '行政處', 'ent10z4' => '2026-04-01 00:00:00']);

        $json = $this->sync(self::allTs('2026-03-15 00:00:00'), ['dev0101' => '6', 'dev0105' => Fixtures::DEV6], $token);

        $this->assertSame(['status', 'ent10'], array_keys($json));
    }

    public function testForcedResetWithoutLocalFormsIsPaginated(): void
    {
        config('FlutterApi')->syncMaxRows = 1;
        $token = (new ApiToken($this->db))->issue(1, 6);
        $this->db->table('dev01')->where('dev0101', 6)->update(['dev0103' => 0, 'dev01z4' => '2026-04-01 00:00:00']);
        $ts = ['dev01' => '2026-03-15 00:00:00', 'ent10' => '2026-03-15 00:00:00', 'sys01' => '2026-03-15 00:00:00'];

        $json = $this->sync($ts, ['dev0101' => '6', 'dev0105' => Fixtures::DEV6], $token);

        $this->assertSame(self::SERVER_TABLES, $json['reset']);
        $this->assertSame([100], self::ids($json, 'fmd01'));
        $this->assertTrue($json['more']);
    }

    public function testNonPositiveRowLimitStillMakesProgress(): void
    {
        $auth = new \App\Libraries\DeviceAuth($this->db);
        $device = $auth->find(5, Fixtures::DEV5)[1];

        $json = (new \App\Libraries\FlutterApi\SyncDelta($auth, $this->db, 0))->build($device, []);

        $this->assertSame([100], self::ids($json, 'fmd01'));
        $this->assertTrue($json['more']);
    }

    public function testFutureDatedChildTimestampDoesNotHideLaterChanges(): void
    {
        // client 的 max(fmd09z4) 被裝置時間在未來的列污染
        $this->db->table('fmd09')->where('fmd0901', 1019)->update(['fmd09z4' => date('Y-m-d H:i:s', time() - 86400)]);
        $ts = self::allTs('2026-03-15 00:00:00');
        $ts['fmd09'] = '2099-01-01 00:00:00';

        $this->assertSame([1019], self::ids($this->sync($ts), 'fmd09'));
    }

    public function testRecentZ4IsHeldEvenWhenZ2IsOld(): void
    {
        $this->db->table('fmd10')->where('fmd1001', 1)->update(['fmd10z4' => date('Y-m-d H:i:s')]);
        $this->assertSame([2], self::ids($this->sync(), 'fmd10'));

        $this->db->table('fmd10')->where('fmd1001', 1)->update(['fmd10z4' => date('Y-m-d H:i:s', time() - 10)]);
        $this->assertSame([1, 2], self::ids($this->sync(), 'fmd10'));
    }

    public function testDeviceChangeResetsEvenWhenDeviceRowHadNoTimestamps(): void
    {
        $token = (new ApiToken($this->db))->issue(1, 6);
        // 原生 insert 建立的設備:z2/z4 皆 NULL → client 本地 max(dev01z4) 為空,送空字串
        $this->db->table('dev01')->where('dev0101', 6)->update(['dev01z2' => null]);
        $ts = self::allTs('2026-03-15 00:00:00');
        $ts['dev01'] = '';
        $params = ['dev0101' => '6', 'dev0105' => Fixtures::DEV6];

        $this->assertSame([], self::ids($this->sync($ts, $params, $token), 'fmd01'));

        $this->db->table('dev01')->where('dev0101', 6)->update(['dev0103' => 0, 'dev01z4' => '2026-04-01 00:00:00']);
        $this->assertSame([100, 101, 102], self::ids($this->sync($ts, $params, $token), 'fmd01'));
    }

    public function testDeviceChangeResetFiresOnlyOnce(): void
    {
        $token = (new ApiToken($this->db))->issue(1, 6);
        $params = ['dev0101' => '6', 'dev0105' => Fixtures::DEV6];
        $this->db->table('dev01')->where('dev0101', 6)->update(['dev0103' => 0, 'dev01z4' => '2026-04-01 00:00:00']);
        $this->assertSame([100, 101, 102], self::ids($this->sync(self::allTs('2026-03-15 00:00:00'), $params, $token), 'fmd01'));

        $ts = self::allTs('2026-03-15 00:00:00');
        $ts['dev01'] = '2026-04-01 00:00:00';
        $this->assertSame(['status' => 'success'], $this->sync($ts, $params, $token));
    }

    public function testMessagesOlderThanRetentionAreNotSent(): void
    {
        config('FlutterApi')->syncMessageDays = 30;
        $old = date('Y-m-d H:i:s', time() - 40 * 86400);
        $recent = date('Y-m-d H:i:s', time() - 86400);
        $this->db->table('dev03')->update(['dev03z2' => $old]);
        $this->fx->insert('dev03', ['dev0301' => 5, 'dev0302' => 0, 'dev0305' => 'recent', 'dev0310' => 1, 'dev03z2' => $recent]);
        $this->fx->insert('dev03', ['dev0301' => 6, 'dev0302' => 5, 'dev0305' => 'old but edited', 'dev0310' => 1, 'dev03z2' => $old, 'dev03z4' => $recent]);

        $this->assertSame([5, 6], self::ids($this->sync(), 'dev03'));
    }
}
