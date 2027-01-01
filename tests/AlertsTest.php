<?php

declare(strict_types=1);

namespace App\Tests;

use App\Alerts;
use PHPUnit\Framework\TestCase;
use TradersPost\Client;
use TradersPost\Relay\Person;
use TradersPost\Streaming\Endpoint;
use TradersPost\Streaming\Message\MessageFactory;

final class AlertsTest extends TestCase
{
    /** @var list<string> */
    private array $told = [];

    public function testAFillIsToldOnceAlsoWhenItWasMissed(): void
    {
        $alerts = new Alerts(function (Person $who, string $text): void {
            $this->told[] = $text;
        });
        $who = new Person('one', 'Test', new Client('none'), static fn () => null);
        $hear = static function (array $message) use ($alerts, $who): void {
            $alerts->happened($who, MessageFactory::make(Endpoint::Trading, [
                'type' => $message['type'],
                'channel' => 'orders',
                'context' => ['connection_account_id' => 'a', 'mode' => 'paper'],
                'part' => 1,
                'parts' => 1,
                'data' => $message['data'],
            ]));
        };
        $order = static fn (string $id, string $filled): array => ['id' => $id, 'symbol' => 'AAPL', 'side' => 'buy', 'filled_quantity' => $filled, 'average_fill_price' => '200'];
        $snapshot = static fn (array ...$orders) => $hear(['type' => 'snapshot', 'data' => ['orders' => $orders]]);
        $changed = static fn (array $order, ?array $fill = null) => $hear(['type' => 'order', 'data' => ['order' => $order, 'fill' => $fill]]);

        $snapshot($order('before', '5'), $order('works', '0'));
        $changed($order('works', '0'));
        $changed($order('works', '3'), ['quantity' => '3', 'price' => '199']);
        $changed($order('works', '3')); // the same once more
        $snapshot($order('before', '5'), $order('works', '10'));
        $snapshot($order('before', '5'), $order('works', '10'));

        self::assertSame(['Filled: buy 3 AAPL at 199.', 'Filled: buy 10 AAPL at 200.'], $this->told);
    }
}
