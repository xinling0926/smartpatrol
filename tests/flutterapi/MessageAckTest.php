<?php

use App\Libraries\DeviceAuth;
use App\Libraries\MessageAck;
use Tests\Support\FlutterApi\Fixtures;
use Tests\Support\FlutterApi\FlutterApiTestCase;

/**
 * @internal
 */
final class MessageAckTest extends FlutterApiTestCase
{
    private MessageAck $ack;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fx->world();
        // 訊息:1 企業1廣播、2 給 dev5、3 給 dev6、4 企業2廣播
        foreach ([[1, 0, 1], [2, 5, 1], [3, 6, 1], [4, 0, 2]] as [$id, $to, $ent]) {
            $this->fx->insert('dev03', ['dev0301' => $id, 'dev0302' => $to, 'dev0303' => 0, 'dev0304' => "t{$id}", 'dev0305' => "m{$id}", 'dev0310' => $ent, 'dev03z2' => Fixtures::OLD]);
        }
        $this->ack = new MessageAck($this->db, new DeviceAuth($this->db));
    }

    private function post(array $extra = []): array
    {
        return array_merge(['sys0101' => '1', 'dev0101' => '5', 'dev0105' => Fixtures::DEV5, 'version' => '3.0'], $extra);
    }

    private function row(int $id): object
    {
        return $this->db->table('dev03')->where('dev0301', $id)->get()->getRow();
    }

    public function testReceiveThenReadStampOnceFirstWins(): void
    {
        $r = $this->ack->handle('receive', $this->post(['dev0301' => '2']));
        $this->assertSame('success', $r['status']);
        $this->assertSame('Receive time updated', $r['info']);
        $this->assertSame($r['dev0308'], $this->row(2)->dev0308);
        $this->assertNull($this->row(2)->dev0309);

        $this->db->table('dev03')->where('dev0301', 2)->update(['dev0308' => '2020-01-01 00:00:00']);
        $again = $this->ack->handle('receive', $this->post(['dev0301' => '2']));
        $this->assertSame('success', $again['status']);
        $this->assertSame('2020-01-01 00:00:00', $this->row(2)->dev0308);

        $read = $this->ack->handle('read', $this->post(['dev0301' => '2']));
        $this->assertSame('Read time updated', $read['info']);
        $this->assertSame($read['dev0309'], $this->row(2)->dev0309);
        $this->assertNull($this->row(2)->dev03z4);
    }

    public function testBroadcastOfOwnEnterpriseIsAllowed(): void
    {
        $this->assertSame('success', $this->ack->handle('read', $this->post(['dev0301' => '1']))['status']);
        $this->assertNotNull($this->row(1)->dev0309);
    }

    public function testMissingDev0301(): void
    {
        $this->assertSame(['status' => 'fail', 'info' => 'Missing dev0301'], $this->ack->handle('read', $this->post()));
        $this->assertSame(['status' => 'fail', 'info' => 'Missing dev0301'], $this->ack->handle('read', $this->post(['dev0301' => 'x'])));
    }

    public function testDeviceMustExistAndBeEnabled(): void
    {
        $cases = [
            [['dev0105' => ''], 'dev01_not_exists'],
            [['dev0105' => 'wrong'], 'dev01_not_exists'],
            [['dev0101' => '7', 'dev0105' => Fixtures::DEV7], 'dev01_not_enable'],
            [['dev0101' => '8', 'dev0105' => Fixtures::DEV8], 'dev01_disable'],
            [['dev0101' => '10', 'dev0105' => Fixtures::DEV10], 'ent10_disable'],
        ];
        foreach ($cases as [$extra, $key]) {
            $this->assertSame(
                ['status' => 'fail', 'info' => lang('Webapi.' . $key)],
                $this->ack->handle('read', $this->post(array_merge(['dev0301' => '1'], $extra))),
                $key
            );
        }
        $this->assertNull($this->row(1)->dev0309);
    }

    public function testInvalidActionAfterDeviceCheck(): void
    {
        $this->assertSame(
            ['status' => 'fail', 'info' => 'Invalid action. Use: receive or read'],
            $this->ack->handle('delete', $this->post(['dev0301' => '1']))
        );
    }

    public function testMessageOutsideDeviceScopeIsRejectedAndUntouched(): void
    {
        foreach (['3', '4', '999'] as $id) {
            $this->assertSame(['status' => 'fail', 'info' => 'Message not found'], $this->ack->handle('read', $this->post(['dev0301' => $id])), $id);
        }
        $this->assertNull($this->row(3)->dev0309);
        $this->assertNull($this->row(4)->dev0309);
    }
}
