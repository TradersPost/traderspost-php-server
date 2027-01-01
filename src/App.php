<?php

declare(strict_types=1);

namespace App;

use Amp\Cancellation;
use Amp\Http\Server\Request;
use Amp\Http\Server\Response;
use TradersPost\OAuth\Scope;
use TradersPost\Relay\Allow;
use TradersPost\Relay\Change;
use TradersPost\Relay\Config;
use TradersPost\Relay\Person;
use TradersPost\Relay\Relay;
use TradersPost\Relay\Store;
use TradersPost\Streaming\Message\Message;
use TradersPost\Streaming\Subscription;

/**
 * Your own code. Your server starts here.
 *
 * It must not block: while `sleep()`, PDO or Guzzle waits, nobody else is served. Use `Amp\delay()` and the libraries of Amp, as `Postgres.php` does.
 */
final readonly class App
{
    /** What the client may ask for. Trading with real money is not in it. */
    private const array SCOPES = [Scope::READ_ACCOUNT, Scope::READ_TRADING, Scope::WRITE_TRADING_PAPER, Scope::STREAM_MARKET, Scope::STREAM_TRADING];

    public function __construct(private Alerts $alerts = new Alerts())
    {
    }

    /**
     * What the client may call: it can read everything, and open the live data. Anything else is refused, orders too. Add what your app needs, one line
     * each, such as `new Allow('POST', '/v1/connection-accounts/[^/]+/orders')`.
     *
     * @return list<Allow>
     */
    public static function allowed(): array
    {
        return [
            new Allow('GET', '/v1(/[A-Za-z0-9%][A-Za-z0-9._~:=!%-]*)+'),
            new Allow('POST', '/v1/streaming/sessions'),
        ];
    }

    public function relay(Settings $settings, ?Store $store = null): Relay
    {
        $relay = new Relay(new Config(
            name: 'traderspost-php-server',
            api: $settings->api,
            address: $settings->address,
            clientAddresses: $settings->clientAddresses,
            allowed: self::allowed(),
            scopes: self::SCOPES,
            store: $store,
            secret: $settings->secret,
            alwaysOn: $settings->alwaysOn,
            start: $this->start(...),
            happened: $this->happened(...),
            before: $this->before(...),
        ));
        $relay->handle('GET /hello', $this->hello(...));

        return $relay;
    }

    /**
     * Called when your code begins for a person: when their app opens live data, or with ALWAYS_ON as soon as they signed in and after each restart. What it
     * subscribes to goes on until they close the app, or with ALWAYS_ON for as long as they are signed in.
     */
    private function start(Person $who): void
    {
        $who->subscribe(Subscription::trade());
        // Prices for a strategy of your own come the same way, from the data of TradersPost or of a broker account:
        //
        //     $who->subscribe(Subscription::bars(['AAPL'], BarTimeframe::_1M, sources: ['traderspost'])); // use TradersPost\Model\BarTimeframe
    }

    /** Gets all of it, in order: orders, positions and prices. `$who->client` is the SDK for the person. */
    private function happened(Person $who, Message $message, Cancellation $stop): void
    {
        $this->alerts->happened($who, $message);
    }

    /** Called before the client changes something, such as an order. Refuse it with `throw new Refused(...)`, or change its body. */
    private function before(Change $change): void
    {
    }

    /** A call of your own. */
    private function hello(Request $request, Person $who): Response
    {
        return Relay::json(['hello' => $who->name]);
    }
}
