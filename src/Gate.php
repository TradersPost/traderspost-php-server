<?php

declare(strict_types=1);

namespace App;

use DateTimeImmutable;
use GuzzleHttp\Client as Http;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\ResponseInterface as Answer;
use Psr\Http\Message\ServerRequestInterface as Request;
use TradersPost\Client;
use TradersPost\Exception\TradersPostException;
use TradersPost\OAuth\OAuth;
use TradersPost\OAuth\OAuthException;
use TradersPost\OAuth\Scope;
use TradersPost\OAuth\TokenSet;

/**
 * Stands between the client of this app and TradersPost.
 *
 * To the client it looks like TradersPost: the same sign-in and the same calls, so the client only needs this address in place of the real one.
 * But the tokens of TradersPost stay here. The client gets a token of this server, which opens nothing else. It is sent in a header and never in a
 * cookie, so no other page can use it and there is nothing to forge.
 *
 * PHP keeps nothing between two requests, so what has to stay is in a file (see `Store`), and people stay signed in after a restart. The file and its
 * locks are for one computer: to run on more than one, put both in a database that they share.
 */
final readonly class Gate
{
    /**
     * What the client may call: it can read everything, and open the live stream. Anything else is refused, orders too. Add what your app needs, one
     * line each, such as ['POST', '/v1/connection-accounts/[^/]+/orders'].
     */
    private const array ALLOWED = [
        ['GET', '/v1(/[A-Za-z0-9%][A-Za-z0-9._~:=!%-]*)+'],
        ['POST', '/v1/streaming/sessions'],
    ];

    /** What the client may ask for. Trading with real money is not in it. */
    private const array SCOPES = [Scope::READ_ACCOUNT, Scope::READ_TRADING, Scope::WRITE_TRADING_PAPER, Scope::STREAM_MARKET, Scope::STREAM_TRADING];

    /**
     * A new connection for each call: when one that was kept turns out to be dead, curl sends the call again by itself. Nor does it follow a
     * redirect, or wait for a "100 Continue", after which it can send the call again too.
     */
    public const array SENT_ONCE = [
        'allow_redirects' => false,
        'expect'          => false,
        'curl'            => [CURLOPT_FRESH_CONNECT => true, CURLOPT_FORBID_REUSE => true],
    ];

    private const array SENT_ON = ['Accept', 'Content-Type', 'Idempotency-Key'];
    private const array SENT_BACK = ['Content-Type', 'Retry-After', 'X-Request-Id'];
    private const int SIGN_IN_SECONDS = 600;
    public const int SESSION_SECONDS = 30 * 24 * 3600;
    /** TradersPost deletes an app that nobody signed in to for 30 days. */
    private const int REGISTERED_SECONDS = 29 * 24 * 3600;

    /** @var list<string> */
    private array $clientAddresses;

    /**
     * @param string       $address         that of this server
     * @param list<string> $clientAddresses the only ones a sign-in goes back to: a scheme of the app or a page
     */
    public function __construct(
        private string $api,
        private string $address,
        private string $name,
        array $clientAddresses,
        private Http $http,
        private Store $store,
    ) {
        $this->clientAddresses = array_map(self::withoutPort(...), $clientAddresses);
    }

    public function handle(Request $request): Answer
    {
        [$path] = explode('?', $request->getRequestTarget());

        return match ($request->getMethod() . ' ' . $path) {
            'GET /.well-known/oauth-authorization-server' => $this->about(),
            'POST /oauth/register' => $this->register(),
            'GET /oauth/authorize' => $this->authorize($request),
            'GET /oauth/back' => $this->back($request),
            'POST /oauth/token' => $this->token($request),
            'POST /oauth/revoke' => $this->revoke($request),
            default => str_starts_with($path, '/v1/') ? $this->passOn($request, $path) : throw new Refused(404, 'not_found', 'There is nothing here.'),
        };
    }

    // --- For your own calls -----------------------------------------------------------------------------------------------------------

    /** The SDK for the person who sent the request. Throws a 401 when nobody is signed in. */
    public function traderspost(Request $request): Client
    {
        return new Client($this->accessToken(self::bearer($request)), $this->api, httpClient: $this->http);
    }

    /** @param array<string, mixed> $body */
    public static function json(array $body, int $status = 200): Answer
    {
        return new Response($status, ['Content-Type' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    // --- The sign-in, as the client sees it -------------------------------------------------------------------------------------------

    private function about(): Answer
    {
        $at = $this->address . '/oauth';

        return self::json([
            'issuer' => $this->address,
            'authorization_endpoint' => $at . '/authorize',
            'token_endpoint' => $at . '/token',
            'registration_endpoint' => $at . '/register',
            'revocation_endpoint' => $at . '/revoke',
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'authorization_response_iss_parameter_supported' => true,
        ]);
    }

    /** There is one client, this app's own. */
    private function register(): Answer
    {
        return self::json(['client_id' => 'client', 'token_endpoint_auth_method' => 'none'], 201);
    }

    /** Sends the person on to TradersPost. The client proves with its challenge that it is the one that asked. */
    private function authorize(Request $request): Answer
    {
        $asked     = self::query($request);
        $address   = $asked['redirect_uri'] ?? '';
        $challenge = $asked['code_challenge'] ?? '';

        if (! in_array(self::withoutPort($address), $this->clientAddresses, true)) {
            throw new Refused(400, 'invalid_request', 'This address is not one of the client of this app.');
        }

        if (($asked['code_challenge_method'] ?? '') !== 'S256' || $challenge === '') {
            throw new Refused(400, 'invalid_request', 'A sign-in needs a code challenge.');
        }

        $this->store->forgetOld();
        ['id' => $registered, 'app' => $app] = $this->registered();

        $wanted = explode(' ', $asked['scope'] ?? '');
        $scopes = array_filter(self::SCOPES, static fn (Scope $scope): bool => in_array($scope->value, $wanted, true));
        $ours   = $this->oauth($app)->newAuthorizationRequest($this->address . '/oauth/back', $scopes ?: [Scope::READ_ACCOUNT]);

        $this->store->keep('sign-in', $ours->state, $registered, [
            'address' => $address,
            'state' => $asked['state'] ?? '',
            'challenge' => $challenge,
            'verifier' => $ours->codeVerifier,
        ], self::SIGN_IN_SECONDS);

        return new Response(302, ['Location' => $ours->url]);
    }

    /** TradersPost sends the person here. The tokens stay, and the client gets a code of this server. */
    private function back(Request $request): Answer
    {
        $state  = self::query($request)['state'] ?? '';
        $signIn = $this->store->take('sign-in', $state) ?? throw new Refused(400, 'invalid_request', 'This sign-in is over. Start it again.');

        ['app' => $app, 'data' => $asked] = $signIn;
        $answer = ['state' => $asked['state'], 'iss' => $this->address];

        try {
            $code   = OAuth::parseCallback($this->address . $request->getRequestTarget(), $state, $app['issuer']);
            $tokens = $this->oauth($app)->exchange($code, $this->address . '/oauth/back', $asked['verifier']);

            $this->store->stillRegistered($signIn['registered'], self::REGISTERED_SECONDS);
            $answer['code'] = self::secret();
            $kept           = ['address' => $asked['address'], 'challenge' => $asked['challenge']] + self::written($tokens);
            $this->store->keep('code', $answer['code'], $signIn['registered'], $kept, self::SIGN_IN_SECONDS);
        } catch (TradersPostException $error) {
            $answer['error'] = $error instanceof OAuthException && $error->errorCode === 'access_denied' ? 'access_denied' : 'server_error';
        }

        $mark = str_contains($asked['address'], '?') ? '&' : '?';

        return new Response(302, ['Location' => $asked['address'] . $mark . http_build_query($answer)]);
    }

    /** Takes the code, once, for a token of this server. */
    private function token(Request $request): Answer
    {
        $sent = self::fields((string) $request->getBody());
        $code = $this->store->take('code', $sent['code'] ?? '');

        if (
            $code === null
            || ($sent['redirect_uri'] ?? '') !== $code['data']['address']
            || ! hash_equals($code['data']['challenge'], OAuth::codeChallenge($sent['code_verifier'] ?? ''))
        ) {
            return self::json(['error' => 'invalid_grant'], 400);
        }

        $token  = self::secret();
        $tokens = self::tokens($code['data']);
        $this->store->keep('session', $token, $code['registered'], self::written($tokens), self::SESSION_SECONDS);

        return self::json([
            'access_token' => $token,
            'token_type' => 'Bearer',
            'expires_in' => self::SESSION_SECONDS,
            'scope' => implode(' ', $tokens->scopes),
        ])->withHeader('Cache-Control', 'no-store');
    }

    /** Signs out: here, and at TradersPost. */
    private function revoke(Request $request): Answer
    {
        $token = self::fields((string) $request->getBody())['token'] ?? '';

        if ($this->store->look('session', $token) !== null) {
            // A renewal that is going on ends first, so that the token it gets is the one that is revoked.
            $session = $this->store->locked('session', $token, fn (): ?array => $this->store->take('session', $token));

            if ($session !== null) {
                $tokens = self::tokens($session['data']);
                $this->oauth($session['app'])->revoke($tokens->refreshToken ?? $tokens->accessToken);
            }
        }

        return new Response(200);
    }

    // --- The calls --------------------------------------------------------------------------------------------------------------------

    /** Sends an allowed call to TradersPost, once. It is never repeated: an order without an answer may have reached the broker. */
    private function passOn(Request $request, string $path): Answer
    {
        $token = self::bearer($request);
        $this->session($token);

        if (! self::allowed($request->getMethod(), $path)) {
            throw new Refused(403, 'not_allowed_here', 'The server of this app does not pass on this call.');
        }

        $to      = $this->api . $request->getRequestTarget();
        $options = self::SENT_ONCE;
        // As it came: the HTTP client would write some characters in another way.
        $options['curl'][CURLOPT_REQUEST_TARGET] = preg_replace('~\Ahttps?://[^/]+~', '', $to);

        try {
            $answer = $this->http->request($request->getMethod(), $to, [
                'headers' => ['Authorization' => 'Bearer ' . $this->accessToken($token)] + self::only(self::SENT_ON, $request),
                'body' => (string) $request->getBody(),
                'http_errors' => false,
            ] + $options);
        } catch (GuzzleException | TradersPostException) {
            // The cause is not kept with it: it holds the call, and so the token.
            throw new Refused(504, 'no_answer', 'TradersPost did not answer. The call may have arrived: look before you repeat it.');
        }

        return new Response($answer->getStatusCode(), self::only(self::SENT_BACK, $answer), $answer->getBody());
    }

    private static function allowed(string $method, string $path): bool
    {
        return stripos($path, '%2e') === false
            && array_any(self::ALLOWED, static fn (array $one): bool => $one[0] === $method && preg_match('{\A' . $one[1] . '\z}', $path) === 1);
    }

    /** @return array{registered: int, app: array<string, string>, data: array<string, string>} */
    private function session(#[\SensitiveParameter] string $token): array
    {
        return $this->store->look('session', $token) ?? throw new Refused(401, 'unauthorized', 'Sign in first.');
    }

    /** The token for TradersPost, renewed when it is about to end. */
    private function accessToken(#[\SensitiveParameter] string $token): string
    {
        $tokens = self::tokens($this->session($token)['data']);

        if ($tokens->expired(60)) {
            $tokens = $this->store->locked('session', $token, fn (): TokenSet => $this->renew($token));
        }

        return $tokens->accessToken;
    }

    /** Only with the lock of the session. */
    private function renew(#[\SensitiveParameter] string $token): TokenSet
    {
        // Another request may have renewed it, or signed out, while this one waited for the lock.
        $session = $this->session($token);
        $tokens  = self::tokens($session['data']);

        if (! $tokens->expired(60)) {
            return $tokens;
        }

        $refreshToken = $tokens->refreshToken ?? throw new Refused(401, 'unauthorized', 'The sign-in has ended. Sign in again.');
        // Gone before it is sent: sending one twice ends the whole sign-in.
        $this->store->change('session', $token, ['refresh' => ''] + $session['data']);

        try {
            $tokens = $this->oauth($session['app'])->refresh($refreshToken);
        } catch (OAuthException $error) {
            if (! $error->isRetryable()) {
                throw new Refused(401, 'unauthorized', 'The sign-in has ended. Sign in again.', $error);
            }

            $this->store->change('session', $token, $session['data']); // it was refused before it was spent

            throw $error;
        }

        $this->store->change('session', $token, self::written($tokens));

        return $tokens;
    }

    /**
     * Makes this server known to TradersPost, at the first sign-in. Tokens are only renewed by the app they were given to, so each session keeps its own.
     *
     * @return array{id: int, app: array<string, string>}
     */
    private function registered(): array
    {
        return $this->store->registered($this->address) ?? $this->store->locked('register', $this->address, function (): array {
            if ($this->store->registered($this->address) === null) {
                $oauth    = new OAuth($this->api, httpClient: $this->http);
                $metadata = $oauth->discover();
                $app      = $oauth->withMetadata($metadata)->register($this->name, [$this->address . '/oauth/back']);
                $this->store->register($this->address, [
                    'client' => $app->clientId,
                    'issuer' => $metadata->issuer,
                    'authorize' => $metadata->authorizationEndpoint,
                    'token' => $metadata->tokenEndpoint,
                    'revoke' => $metadata->revocationEndpoint,
                ], self::REGISTERED_SECONDS);
            }

            return $this->store->registered($this->address) ?? throw new \LogicException('It was registered a moment ago.');
        });
    }

    /** @param array<string, string> $app */
    private function oauth(array $app): OAuth
    {
        return new OAuth(
            $this->api,
            $app['client'],
            httpClient: $this->http,
            authorizationEndpoint: $app['authorize'] ?: null,
            tokenEndpoint: $app['token'] ?: null,
            revocationEndpoint: $app['revoke'] ?: null,
        );
    }

    /** @return array<string, string> */
    private static function written(#[\SensitiveParameter] TokenSet $tokens): array
    {
        return [
            'access' => $tokens->accessToken,
            'refresh' => $tokens->refreshToken ?? '',
            'scopes' => implode(' ', $tokens->scopes),
            'expires' => (string) $tokens->expiresAt?->getTimestamp(),
        ];
    }

    /** @param array<string, string> $written */
    private static function tokens(#[\SensitiveParameter] array $written): TokenSet
    {
        return new TokenSet(
            $written['access'],
            refreshToken: $written['refresh'] ?: null,
            scopes: $written['scopes'] === '' ? [] : explode(' ', $written['scopes']),
            expiresAt: $written['expires'] === '' ? null : new DateTimeImmutable('@' . $written['expires']),
        );
    }

    private static function secret(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    /** On this computer the port can change, so it does not count there. */
    private static function withoutPort(string $address): string
    {
        return preg_match('~\A(http://(?:localhost|127\.0\.0\.1))(?::[0-9]+)?/?\z~', $address, $here) === 1 ? $here[1] . '/' : $address;
    }

    private static function bearer(Request $request): string
    {
        return preg_match('~\ABearer (.+)\z~i', $request->getHeaderLine('Authorization'), $found) === 1 ? $found[1] : '';
    }

    /**
     * @param list<string> $names
     *
     * @return array<string, string>
     */
    private static function only(array $names, Request|Answer $message): array
    {
        $found = [];

        foreach ($names as $name) {
            if ($message->hasHeader($name)) {
                $found[$name] = $message->getHeaderLine($name);
            }
        }

        return $found;
    }

    /** @return array<array-key, string> */
    private static function query(Request $request): array
    {
        return self::fields(explode('?', $request->getRequestTarget(), 2)[1] ?? '');
    }

    /** @return array<array-key, string> */
    private static function fields(#[\SensitiveParameter] string $encoded): array
    {
        parse_str($encoded, $fields);

        return array_filter($fields, is_string(...));
    }
}
