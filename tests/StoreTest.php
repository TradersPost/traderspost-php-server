<?php

declare(strict_types=1);

namespace App\Tests;

use Amp\Future;
use App\Postgres;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use TradersPost\Relay\MemoryStore;
use TradersPost\Relay\Store;

use function Amp\async;
use function Amp\delay;

/** The store in memory and, with TEST_DATABASE_URL, the one in PostgreSQL. Add yours: all must do the same. */
final class StoreTest extends TestCase
{
    public function testTheOneInMemory(): void
    {
        self::keepsWhatItShould(new MemoryStore());
        self::claims(new MemoryStore());
    }

    public function testTheOneInPostgres(): void
    {
        $address = getenv('TEST_DATABASE_URL') ?: self::markTestSkipped('TEST_DATABASE_URL is not set.');
        // Processes that start at the same time.
        $stores = array_map(static fn (): Postgres => new Postgres($address), range(1, 5));
        Future\await(array_map(static fn (Postgres $one): Future => async($one->open(...)), $stores));
        self::keepsWhatItShould($stores[0]);
        self::claims($stores[0]);

        foreach ($stores as $one) {
            $one->close();
        }
    }

    private static function keepsWhatItShould(Store $store): void
    {
        $key = 'test/' . bin2hex(random_bytes(8)) . '/';
        self::assertNull($store->get($key . 'a'));
        $bytes = random_bytes(2000) . "\0'\\";
        $store->put($key . 'a', 'one', new DateTimeImmutable('+1 hour'));
        $store->put($key . 'a', $bytes, new DateTimeImmutable('+1 hour'));
        $store->put($key . 'old', 'gone', new DateTimeImmutable('-1 second'));
        self::assertSame($bytes, $store->get($key . 'a'));
        self::assertNull($store->get($key . 'old'));
        self::assertSame([$key . 'a'], $store->keys($key));
        self::assertFalse($store->delete($key . 'old'));
        // Of many at the same time one takes it, and one gets the claim.
        $took = Future\await(array_map(static fn (): Future => async(static fn (): bool => $store->delete($key . 'a')), range(1, 20)));
        $claimed = Future\await(array_map(static fn (int $i): Future => async(static fn (): bool => $store->claim($key . 'a', "holder {$i}", 3600)), range(1, 20)));
        self::assertCount(1, array_filter($took));
        self::assertCount(1, array_filter($claimed));
        self::assertNull($store->get($key . 'a')); // a claim is not a value
    }

    /** A claim can be longer, given back and run out. */
    private static function claims(Store $store): void
    {
        $key = 'test/' . bin2hex(random_bytes(8));

        foreach ([['one', 3600, true], ['two', 3600, false], ['two', 0, false], ['one', 3600, true], ['one', 0, true], ['two', 0.3, true], ['one', 3600, false]] as $i => [$holder, $seconds, $gets]) {
            self::assertSame($gets, $store->claim($key, $holder, $seconds), "Step {$i}");
        }

        delay(0.4);
        self::assertTrue($store->claim($key, 'one', 3600));
    }
}
