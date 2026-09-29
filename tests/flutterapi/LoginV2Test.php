<?php

use App\Libraries\FlutterApi\ApiToken;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\FlutterApi\Fixtures;
use Tests\Support\FlutterApi\FlutterApiTestCase;

/**
 * @internal
 */
final class LoginV2Test extends FlutterApiTestCase
{
    use FeatureTestTrait;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fx->world();
    }

    private function login(array $overrides = []): array
    {
        $params = array_merge([
            'user' => 'alice', 'pass' => Fixtures::PASS, 'dev0101' => '5', 'dev0105' => Fixtures::DEV5,
            'dev0107' => '', 'sys0101' => '0', 'version' => '4.0.0', 'os_model' => 'Pixel',
        ], $overrides);

        $result = $this->post('webapi/loginV2', $params);
        $result->assertStatus(200);
        $this->assertStringStartsWith('application/json', $result->response()->getHeaderLine('Content-Type'));

        return json_decode($result->response()->getBody(), true);
    }

    private function device(int $id): object
    {
        return $this->db->table('dev01')->where('dev0101', $id)->get()->getRow();
    }

    private static function deviceError(string $key): string
    {
        return sprintf('%s，%s', lang('Webapi.' . $key), lang('Webapi.cannot_login'));
    }

    public function testSuccessReturnsTokenUserAndSettings(): void
    {
        $json = $this->login();

        $this->assertSame('success', $json['status']);
        $this->assertSame(lang('Webapi.user_login_success'), $json['info']);
        $this->assertSame(1, $json['sys0101']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $json['token']);
        $this->assertSame(['pad03_enable', 'pad04_enable', 'power_low_alert'], array_column($json['set01'], 'set0102'));
        $this->assertSame([0, 0, '20'], array_column($json['set01'], 'set0103'));
        $this->assertSame(1, (new ApiToken($this->db))->verify($json['token'], 5));
    }

    public function testSuccessRecordsDeviceAndLastLogin(): void
    {
        $this->login();

        $device = $this->device(5);
        $this->assertSame('v4.0.0', $device->dev0111);
        $this->assertNotNull($device->dev0109);
        $this->assertStringContainsString('Pixel', $device->dev0113);
        $this->assertNull($device->dev01z4);
        $this->assertNotNull($this->db->table('sys01')->where('sys0101', 1)->get()->getRow()->sys0112);
    }

    public function testPowerLowAlertComesFromSys10(): void
    {
        $this->fx->insert('sys10', ['sys1002' => 'power_low_alert', 'sys1003' => '35']);

        $this->assertSame('35', $this->login()['set01'][2]['set0103']);
    }

    public function testPushTokenWrittenOnlyOnSuccessAndOnlyIfItFits(): void
    {
        $this->login(['dev0107' => 'chan-123', 'pass' => 'wrong']);
        $this->assertNull($this->device(5)->dev0107);

        $this->login(['dev0107' => 'chan-123']);
        $this->assertSame('chan-123', $this->device(5)->dev0107);

        $this->login(['dev0107' => str_repeat('x', 31)]);
        $this->assertSame('chan-123', $this->device(5)->dev0107);

        $this->login(['dev0107' => 'null']);
        $this->assertSame('chan-123', $this->device(5)->dev0107);
    }

    public function testWrongPasswordAndUnknownUserShareOneMessage(): void
    {
        $wrongPass = $this->login(['pass' => 'nope']);
        $unknown = $this->login(['user' => 'nobody']);

        $this->assertSame(['status' => 'error', 'info' => lang('Webapi.user_login_fail')], $wrongPass);
        $this->assertSame($wrongPass, $unknown);
    }

    public function testEmptyCredentials(): void
    {
        $this->assertSame(['status' => 'error', 'info' => lang('Webapi.sys0102_empty')], $this->login(['user' => '']));
        $this->assertSame(['status' => 'error', 'info' => lang('Webapi.sys0105_empty')], $this->login(['pass' => '']));
    }

    public function testDeviceRejectionsMatchLegacyMessages(): void
    {
        $this->assertSame(lang('Webapi.dev01_not_exists'), $this->login(['dev0105' => ''])['info']);
        $this->assertSame(lang('Webapi.dev01_not_exists'), $this->login(['dev0105' => Fixtures::DEV6])['info']);
        $this->assertSame(self::deviceError('dev01_not_enable'), $this->login(['dev0101' => '7', 'dev0105' => Fixtures::DEV7])['info']);
        $this->assertSame(self::deviceError('dev01_disable'), $this->login(['dev0101' => '8', 'dev0105' => Fixtures::DEV8])['info']);
        $this->assertSame(self::deviceError('ent10_disable'), $this->login(['dev0101' => '10', 'dev0105' => Fixtures::DEV10])['info']);
        $this->assertSame(0, $this->db->table('api01')->countAllResults());
    }

    public function testDisabledAccount(): void
    {
        $this->assertSame(['status' => 'error', 'info' => lang('Webapi.sys01_not_enable')], $this->login(['user' => 'dave']));
    }

    public function testDepartmentRestrictedDevice(): void
    {
        $restricted = ['dev0101' => '6', 'dev0105' => Fixtures::DEV6];

        $this->assertSame('success', $this->login($restricted)['status']);
        $this->assertSame(
            sprintf(lang('Webapi.dev01_format01'), '廠務部'),
            $this->login(array_merge($restricted, ['user' => 'bob']))['info']
        );
    }

    public function testUserFromAnotherEnterprise(): void
    {
        $this->assertSame(['status' => 'error', 'info' => lang('Webapi.ent01_not_exists')], $this->login(['user' => 'carol']));
    }

    public function testLockoutAfterThreeFailures(): void
    {
        foreach (range(1, 3) as $ignored) {
            $this->login(['pass' => 'bad']);
        }

        $this->assertSame(
            sprintf('%s，%s', lang('Webapi.user_lock'), lang('Webapi.contact_admin')),
            $this->login()['info']
        );
    }

    public function testAdAccountWithoutDirectoryIsLoginFailNotServerError(): void
    {
        $this->assertSame(['status' => 'error', 'info' => lang('Webapi.user_login_fail')], $this->login(['user' => 'eve']));
    }

    public function testBrokenLoginAttemptTablesDoNotBlockLogin(): void
    {
        $this->db->query('DROP TABLE ' . $this->db->prefixTable('log01'));
        $this->db->query('DROP TABLE ' . $this->db->prefixTable('log02'));

        $this->assertSame('success', $this->login()['status']);
        $this->assertSame(lang('Webapi.user_login_fail'), $this->login(['pass' => 'bad'])['info']);
    }

    public function testReloginOnSameDeviceRevokesPreviousToken(): void
    {
        $first = $this->login()['token'];
        $second = $this->login()['token'];

        $tokens = new ApiToken($this->db);
        $this->assertNull($tokens->verify($first, 5));
        $this->assertSame(1, $tokens->verify($second, 5));
    }
}
