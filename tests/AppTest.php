<?php

declare(strict_types=1);

namespace App\Tests;

use App\App;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use TradersPost\Relay\Allow;

final class AppTest extends TestCase
{
    /** What the client may call, and what is next to it. */
    #[TestWith(['GET', '/v1/connection-accounts/a/positions/BTC%2FUSD', true])]
    #[TestWith(['POST', '/v1/streaming/sessions', true])]
    #[TestWith(['POST', '/v1/connection-accounts/a/orders', false])]
    #[TestWith(['DELETE', '/v1/strategies/a', false])]
    #[TestWith(['GET', '/v1/../oauth/token', false])]
    public function testTheClientMayReadAndNotTrade(string $method, string $path, bool $may): void
    {
        self::assertSame($may, array_any(App::allowed(), static fn (Allow $one): bool => $one->matches($method, $path)));
    }
}
