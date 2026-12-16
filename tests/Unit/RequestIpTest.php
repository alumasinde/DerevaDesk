<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\Request;
use PHPUnit\Framework\TestCase;

final class RequestIpTest extends TestCase
{
    private static function request(string $remote, ?string $forwarded = null): Request
    {
        $headers = $forwarded === null ? [] : ['x-forwarded-for' => $forwarded];
        return new Request('GET', '/', [], [], $headers, ['REMOTE_ADDR' => $remote]);
    }

    public function testForwardedForIsIgnoredWithoutTrustedProxies(): void
    {
        self::assertSame('10.0.0.5', self::request('10.0.0.5', '1.2.3.4')->ip());
    }

    public function testForwardedForIsIgnoredFromAnUntrustedPeer(): void
    {
        $r = self::request('203.0.113.9', '1.2.3.4')->withTrustedProxies(['127.0.0.1']);
        self::assertSame('203.0.113.9', $r->ip());
    }

    public function testClientAddressIsTakenFromATrustedProxy(): void
    {
        $r = self::request('127.0.0.1', '196.201.214.200')->withTrustedProxies(['127.0.0.1']);
        self::assertSame('196.201.214.200', $r->ip());
    }

    public function testASpoofedLeftEntryDoesNotWin(): void
    {
        // The client sent "X-Forwarded-For: 1.1.1.1"; the proxy appended the real address.
        $r = self::request('172.18.0.2', '1.1.1.1, 41.90.1.2')->withTrustedProxies(['172.16.0.0/12']);
        self::assertSame('41.90.1.2', $r->ip());
    }

    public function testChainsOfTrustedProxiesAreSkipped(): void
    {
        $r = self::request('127.0.0.1', '41.90.1.2, 10.1.2.3')->withTrustedProxies(['127.0.0.1', '10.0.0.0/8']);
        self::assertSame('41.90.1.2', $r->ip());
    }

    public function testGarbageInTheHeaderFallsBackToThePeer(): void
    {
        $r = self::request('127.0.0.1', 'not-an-ip')->withTrustedProxies(['127.0.0.1']);
        self::assertSame('127.0.0.1', $r->ip());
    }

    public function testCidrMatching(): void
    {
        self::assertTrue(Request::ipInRange('172.20.1.1', '172.16.0.0/12'));
        self::assertFalse(Request::ipInRange('172.32.0.1', '172.16.0.0/12'));
        self::assertTrue(Request::ipInRange('2001:db8::1', '2001:db8::/32'));
        self::assertFalse(Request::ipInRange('10.0.0.1', '2001:db8::/32'));
        self::assertFalse(Request::ipInRange('10.0.0.1', '10.0.0.0/99'));
        self::assertTrue(Request::ipInRange('10.0.0.1', '10.0.0.1'));
    }
}
