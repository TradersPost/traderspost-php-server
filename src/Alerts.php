<?php

declare(strict_types=1);

namespace App;

use Closure;
use TradersPost\Model\Order;
use TradersPost\Relay\Person;
use TradersPost\Streaming\Message\ContextMessage;
use TradersPost\Streaming\Message\Message;
use TradersPost\Streaming\Message\OrderEvent;
use TradersPost\Streaming\Message\Snapshot;

/** An example of your own code: it tells of every fill. With ALWAYS_ON it does so when no app is open too. */
final class Alerts
{
    /** @var array<string, string> how much of each order was filled when it was last heard of */
    private array $filled = [];
    /** @var array<string, bool> the accounts whose orders were heard of before */
    private array $known = [];
    /** @var Closure(Person, string): void */
    private readonly Closure $notify;

    /** @param (Closure(Person, string): void)|null $notify */
    public function __construct(?Closure $notify = null)
    {
        $this->notify = $notify ?? self::notify(...);
    }

    /** Where an alert goes. Here it is only printed. A mail, a text message or a chat goes in its place. */
    private static function notify(Person $who, string $text): void
    {
        error_log($text);
    }

    public function happened(Person $who, Message $message): void
    {
        if ($message instanceof OrderEvent) {
            $order = $message->toOrder();

            if ($order !== null && $this->isNews($who, $message, $order)) {
                $fill = $message->fill();
                ($this->notify)($who, self::describe($order, $fill['quantity'] ?? null, $fill['price'] ?? null));
            }
        } elseif ($message instanceof Snapshot && $message->channel() === 'orders') {
            // The first one says what was there before. A later one comes after an interruption, and tells what was missed.
            $account = self::account($who, $message);
            $missed = $this->known[$account] ?? false;
            $this->known[$account] = $missed || $message->part() === $message->parts();

            foreach ($message->orders() as $order) {
                if ($this->isNews($who, $message, $order) && $missed) {
                    ($this->notify)($who, self::describe($order));
                }
            }
        }
    }

    /** Whether more of the order is filled than was known. */
    private function isNews(Person $who, ContextMessage $message, Order $order): bool
    {
        if ($order->getId() === null) {
            return false;
        }

        $key = self::account($who, $message) . ' ' . $order->getId();
        $before = $this->filled[$key] ?? '';
        $this->filled[$key] = $order->getFilledQuantity() ?? '';

        return $this->filled[$key] !== $before && trim($this->filled[$key], '0.') !== '';
    }

    private static function account(Person $who, ContextMessage $message): string
    {
        $context = $message->context();

        return "{$who->accountId} {$context->connectionAccountId} {$context->mode}";
    }

    /** With the quantity and price of one execution, or else of all of them so far. */
    private static function describe(Order $order, mixed $quantity = null, mixed $price = null): string
    {
        $quantity = is_string($quantity) ? $quantity : $order->getFilledQuantity();
        $price = is_string($price) ? $price : $order->getAverageFillPrice();

        return "Filled: {$order->getSide()?->value} {$quantity} {$order->getSymbol()}" . ($price === null ? '.' : " at {$price}.");
    }
}
