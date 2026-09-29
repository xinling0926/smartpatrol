<?php

use App\Models\Sys01Model;
use Tests\Support\FlutterApi\FlutterApiTestCase;

/**
 * @internal
 */
final class Sys01TouchTest extends FlutterApiTestCase
{
    public function testTouchUpdatedStampsOnlyThatUser(): void
    {
        $this->fx->world();
        $before = date('Y-m-d H:i:s');

        $this->assertTrue(model(Sys01Model::class)->touchUpdated(1));

        $alice = $this->db->table('sys01')->where('sys0101', 1)->get()->getRow();
        $bob = $this->db->table('sys01')->where('sys0101', 2)->get()->getRow();
        $this->assertSame(1, (int) $alice->sys01z3);
        $this->assertGreaterThanOrEqual($before, $alice->sys01z4);
        $this->assertNull($bob->sys01z4);
    }

    public function testTouchUpdatedRecordsActor(): void
    {
        $this->fx->world();

        model(Sys01Model::class)->touchUpdated(1, 9);

        $this->assertSame(9, (int) $this->db->table('sys01')->where('sys0101', 1)->get()->getRow()->sys01z3);
    }
}
