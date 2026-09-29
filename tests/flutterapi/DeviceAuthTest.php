<?php

use App\Libraries\DeviceAuth;
use Tests\Support\FlutterApi\Fixtures;
use Tests\Support\FlutterApi\FlutterApiTestCase;

/**
 * @internal
 */
final class DeviceAuthTest extends FlutterApiTestCase
{
    private DeviceAuth $auth;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fx->world();
        $this->auth = new DeviceAuth($this->db);
    }

    private function user(int $id): object
    {
        return $this->db->table('sys01')->where('sys0101', $id)->get()->getRow();
    }

    public function testFindsEnabledDeviceWithEnterpriseAndDepartmentName(): void
    {
        [$code, $device] = $this->auth->find(6, Fixtures::DEV6);

        $this->assertSame(DeviceAuth::OK, $code);
        $this->assertSame(6, (int) $device->dev0101);
        $this->assertSame(1, (int) $device->ent0104);
        $this->assertSame('廠務部', $device->ent1004);
    }

    /** 回歸:BaseModel::getBy 會略過空字串條件,只比 dev0101 就能冒用設備。 */
    public function testRequiresBothIdAndSecret(): void
    {
        $this->assertSame([DeviceAuth::NOT_FOUND, null], $this->auth->find(5, ''));
        $this->assertSame([DeviceAuth::NOT_FOUND, null], $this->auth->find(5, '   '));
        $this->assertSame([DeviceAuth::NOT_FOUND, null], $this->auth->find(0, Fixtures::DEV5));
        $this->assertSame([DeviceAuth::NOT_FOUND, null], $this->auth->find(5, 'wrong'));
        $this->assertSame([DeviceAuth::NOT_FOUND, null], $this->auth->find(5, Fixtures::DEV6));
    }

    public function testStatusCodesMatchLegacyLogin(): void
    {
        $this->assertSame(DeviceAuth::NOT_ENABLED, $this->auth->find(7, Fixtures::DEV7)[0]);
        $this->assertSame(DeviceAuth::DISABLED, $this->auth->find(8, Fixtures::DEV8)[0]);
        $this->assertSame(DeviceAuth::ENT_DISABLED, $this->auth->find(10, Fixtures::DEV10)[0]);
        $this->assertSame(DeviceAuth::OK, $this->auth->find(9, Fixtures::DEV9)[0]);
    }

    public function testDeviceWithoutEnterpriseRowIsNotFound(): void
    {
        $this->fx->device(11, 99, 0, 'ffffffffffffffff', 1);

        $this->assertSame(DeviceAuth::NOT_FOUND, $this->auth->find(11, 'ffffffffffffffff')[0]);
    }

    public function testStatusCodesAreWebapiLanguageKeys(): void
    {
        foreach ([DeviceAuth::NOT_FOUND, DeviceAuth::NOT_ENABLED, DeviceAuth::DISABLED, DeviceAuth::ENT_DISABLED] as $code) {
            $this->assertNotSame('Webapi.' . $code, lang('Webapi.' . $code));
        }
    }

    public function testDepartmentScopeIncludesAllDescendants(): void
    {
        $this->assertNull($this->auth->departmentScope($this->auth->find(5, Fixtures::DEV5)[1]));

        $scope = $this->auth->departmentScope($this->auth->find(6, Fixtures::DEV6)[1]);
        sort($scope);
        $this->assertSame([10, 11, 13], $scope);
    }

    public function testUserEnterpriseAndScopeChecks(): void
    {
        $device = $this->auth->find(6, Fixtures::DEV6)[1];
        $scope = $this->auth->departmentScope($device);

        $this->assertTrue($this->auth->userInEnterprise($this->user(1), $device));
        $this->assertTrue($this->auth->userInEnterprise($this->user(2), $device));
        $this->assertFalse($this->auth->userInEnterprise($this->user(3), $device));

        $this->assertTrue(DeviceAuth::inScope($this->user(1), $scope));
        $this->assertFalse(DeviceAuth::inScope($this->user(2), $scope));
        $this->assertTrue(DeviceAuth::inScope($this->user(2), null));
    }
}
