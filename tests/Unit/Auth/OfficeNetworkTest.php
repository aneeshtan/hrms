<?php

namespace Tests\Unit\Auth;

use App\Auth\OfficeNetwork;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class OfficeNetworkTest extends TestCase
{
    /**
     * @return array<string, array{string, string, bool}>
     */
    public static function addresses(): array
    {
        return [
            'exact address' => ['203.0.113.10', '203.0.113.10', true],
            'different address' => ['203.0.113.10', '203.0.113.11', false],
            'inside a network' => ['203.0.113.0/24', '203.0.113.50', true],
            'outside a network' => ['203.0.113.0/24', '203.0.114.50', false],
            'ipv6 network' => ['2001:db8::/32', '2001:db8::1', true],
            'ipv6 outside the network' => ['2001:db8::/32', '2001:db9::1', false],
            'expanded ipv6 matches the compressed form' => ['2001:db8::1', '2001:0db8:0000:0000:0000:0000:0000:0001', true],
            'ipv4 network does not match ipv6' => ['203.0.113.0/24', '2001:db8::1', false],
            'wildcard is not every address' => ['*', '203.0.113.10', false],
            'whole internet is not an office' => ['0.0.0.0/0', '203.0.113.10', false],
            'empty list misses' => ['', '127.0.0.1', false],
        ];
    }

    #[DataProvider('addresses')]
    public function test_matches_only_listed_office_addresses(string $entry, string $ip, bool $listed): void
    {
        config(['hr.auth.office_ips' => $entry === '' ? [] : [$entry]]);

        $this->assertSame($listed, (new OfficeNetwork)->contains($ip));
    }
}
