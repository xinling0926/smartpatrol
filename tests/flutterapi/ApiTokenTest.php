<?php

use App\Libraries\FlutterApi\ApiToken;
use Tests\Support\FlutterApi\FlutterApiTestCase;

/**
 * @internal
 */
final class ApiTokenTest extends FlutterApiTestCase
{
    private ApiToken $tokens;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tokens = new ApiToken($this->db, 30);
    }

    public function testIssueReturns64HexAndStoresOnlyHash(): void
    {
        $token = $this->tokens->issue(1, 5);

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $token);
        $row = $this->db->table('api01')->get()->getRow();
        $this->assertSame(hash('sha256', $token), $row->api0102);
        $this->assertSame(1, (int) $row->api0103);
        $this->assertSame(5, (int) $row->api0104);
        $this->assertGreaterThan(date('Y-m-d H:i:s', time() + 29 * 86400), $row->api0105);
        $this->assertNotNull($row->api01z2);
    }

    public function testVerifyReturnsUserAndSlidesExpiry(): void
    {
        $token = $this->tokens->issue(1, 5);
        $this->db->table('api01')->update(['api0105' => date('Y-m-d H:i:s', time() + 60)]);

        $this->assertSame(1, $this->tokens->verify($token, 5));

        $row = $this->db->table('api01')->get()->getRow();
        $this->assertGreaterThan(date('Y-m-d H:i:s', time() + 29 * 86400), $row->api0105);
        $this->assertNotNull($row->api0106);
    }

    public function testVerifyRejectsWrongDeviceMalformedUnknownAndExpired(): void
    {
        $token = $this->tokens->issue(1, 5);

        $this->assertNull($this->tokens->verify($token, 6));
        $this->assertNull($this->tokens->verify($token, 0));
        $this->assertNull($this->tokens->verify(strtoupper($token), 5));
        $this->assertNull($this->tokens->verify('abc', 5));
        $this->assertNull($this->tokens->verify(str_repeat('0', 64), 5));

        $this->db->table('api01')->update(['api0105' => date('Y-m-d H:i:s', time() - 1)]);
        $this->assertNull($this->tokens->verify($token, 5));
    }

    public function testReissueOnSameDeviceRevokesOnlyThatDevice(): void
    {
        $old = $this->tokens->issue(1, 5);
        $other = $this->tokens->issue(2, 6);
        $new = $this->tokens->issue(2, 5);

        $this->assertNull($this->tokens->verify($old, 5));
        $this->assertSame(2, $this->tokens->verify($new, 5));
        $this->assertSame(2, $this->tokens->verify($other, 6));
    }

    public function testIssuePurgesExpiredTokens(): void
    {
        $this->tokens->issue(1, 6);
        $this->db->table('api01')->update(['api0105' => date('Y-m-d H:i:s', time() - 1)]);

        $this->tokens->issue(1, 5);

        $this->assertSame(1, $this->db->table('api01')->countAllResults());
    }

    public function testBearerParsing(): void
    {
        $this->assertSame('abc', ApiToken::bearer('Bearer abc'));
        $this->assertSame('tok', ApiToken::bearer('  bearer   tok  '));
        $this->assertSame('xyz', ApiToken::bearer('', 'Bearer xyz'));
        $this->assertSame('', ApiToken::bearer('Basic Zm9vOmJhcg=='));
        $this->assertSame('', ApiToken::bearer(''));
        $this->assertSame('', ApiToken::bearer('Bearer a b'));
    }
}
