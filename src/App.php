<?php

declare(strict_types=1);

namespace App;

use GuzzleHttp\Client as Http;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\ResponseInterface as Answer;
use Psr\Http\Message\ServerRequestInterface as Request;
use TradersPost\Exception\ApiErrorException;
use TradersPost\Exception\TradersPostException;

final readonly class App
{
    /** Where a sign-in may go back to: the client of this app, in a browser on this computer and on a phone. The last is the `scheme` in its app.json. */
    private const string CLIENT_ADDRESSES = 'http://localhost/ http://127.0.0.1/ com.example.traderspostphpserver://signed-in';

    private Gate $gate;

    /**
     * @param list<string> $clientAddresses
     * @param string       $folder          where the state is kept: only this server may read it
     */
    public function __construct(string $api, string $address, array $clientAddresses, Http $http, string $folder)
    {
        $this->gate = new Gate($api, $address, 'traderspost-php-server', $clientAddresses, $http, new Store($folder, $api));
    }

    public static function fromEnvironment(): self
    {
        return new self(
            api: rtrim(getenv('TRADERSPOST_BASE_URL') ?: 'https://api.traderspost.io', '/'),
            address: getenv('ADDRESS') ?: 'http://127.0.0.1:' . (getenv('PORT') ?: '8000'),
            clientAddresses: preg_split('/\s+/', getenv('CLIENT_ADDRESSES') ?: self::CLIENT_ADDRESSES, flags: PREG_SPLIT_NO_EMPTY) ?: [],
            http: new Http(['handler' => HandlerStack::create(new CurlHandler()), 'timeout' => 30, 'connect_timeout' => 10] + Gate::SENT_ONCE),
            folder: __DIR__ . '/../var',
        );
    }

    public function handle(Request $request): Answer
    {
        if ($request->getMethod() === 'OPTIONS') {
            $answer = new Response(204, [
                'Access-Control-Allow-Methods' => 'GET, POST, PUT, PATCH, DELETE',
                'Access-Control-Allow-Headers' => $request->getHeaderLine('Access-Control-Request-Headers') ?: '*',
                'Access-Control-Max-Age' => '600',
            ]);
        } else {
            try {
                $answer = $this->route($request);
            } catch (Refused $refused) {
                $answer = $refused->answer;
            } catch (TradersPostException $error) {
                // TradersPost refused a call of your own, or did not answer.
                $status = $error instanceof ApiErrorException && $error->status >= 400 ? $error->status : 502;
                $answer = new Refused($status, 'traderspost_failed', 'TradersPost did not do this.')->answer;
            }
        }

        // Any page may ask, as only the client has a token. There are no cookies.
        return $answer->withHeader('Access-Control-Allow-Origin', '*')->withHeader('Access-Control-Expose-Headers', '*');
    }

    /** Add the calls of your own here. */
    private function route(Request $request): Answer
    {
        [$path] = explode('?', $request->getRequestTarget());

        return match ($request->getMethod() . ' ' . $path) {
            'GET /hello' => $this->hello($request),
            default => $this->gate->handle($request),
        };
    }

    /** A call of your own, made with the SDK for the person who is signed in. Your server starts here. */
    private function hello(Request $request): Answer
    {
        $account = $this->gate->traderspost($request)->account()->get();

        return Gate::json(['hello' => $account->getName()]);
    }
}
