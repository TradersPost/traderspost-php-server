<?php

declare(strict_types=1);

namespace App\Tests;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

/**
 * Answers as TradersPost does. Each sign-in and each renewal gives new tokens, and a refresh token works once. It writes the calls to a file, so that it
 * sees those of other processes too.
 *
 * @phpstan-type Call array{path: string, headers: array<string, string>, body: string, refused: bool}
 */
final class FakeTradersPost
{
    public const string ACCOUNT = '{"id":"00000000-0000-4000-b000-000000000001","name":"Test account","status":"paid","timezone":"America/New_York","is_active":true}';

    public int $lasts = 3600;
    public bool $answers = true;
    public bool $ended = false;
    /** The status with which it refuses a renewal. The refresh token is not spent by it. */
    public ?int $refusesRenewal = null;
    /** How long a renewal takes, in microseconds. */
    public int $renewalTakes = 0;

    public function __construct(private readonly string $file)
    {
    }

    /** @param array<array-key, mixed> $options */
    public function __invoke(RequestInterface $request, array $options): PromiseInterface
    {
        $path = $request->getUri()->getPath();
        $body = (string) $request->getBody();
        parse_str($body, $sent);
        $renewal = ($sent['grant_type'] ?? '') === 'refresh_token';
        $before  = $this->to('/oauth/token');
        $call    = [
            'path' => $path,
            'headers' => array_map(static fn (array $values): string => implode(', ', $values), array_change_key_case($request->getHeaders())),
            'body' => $body,
            'refused' => $renewal && $this->refusesRenewal !== null,
        ];
        file_put_contents($this->file, json_encode($call, JSON_THROW_ON_ERROR) . "\n", FILE_APPEND | LOCK_EX);

        if (! $this->answers && ($path === '/oauth/token' || str_starts_with($path, '/v1/'))) {
            return Create::rejectionFor(new ConnectException('no answer', $request));
        }

        if ($renewal) {
            usleep($this->renewalTakes);

            if ($this->refusesRenewal !== null || array_any($before, static fn (array $call): bool => $call['body'] === $body && ! $call['refused'])) {
                return self::json($this->refusesRenewal ?? 400, '{"error":"invalid_grant"}');
            }
        }

        $number = count($before) + 1;
        $at     = 'https://api.test/oauth';

        return match (true) {
            $path === '/.well-known/oauth-authorization-server' => self::json(200, '{"issuer":"https://api.test","authorization_endpoint":"' . $at . '/authorize","token_endpoint":"' . $at . '/token","registration_endpoint":"' . $at . '/register","revocation_endpoint":"' . $at . '/revoke"}'),
            $path === '/oauth/register' => self::json(201, '{"client_id":"tp-app"}'),
            $path === '/oauth/token' => self::json(200, '{"access_token":"access-' . $number . '","refresh_token":"refresh-' . $number . '","expires_in":' . $this->lasts . ',"scope":"read:account"}'),
            $path === '/oauth/revoke' => self::json(200, '{}'),
            $this->ended => self::json(401, '{"type":"about:blank","title":"Unauthorized","status":401,"code":"unauthorized","detail":"Over."}', 'application/problem+json'),
            $path === '/v1/account' => self::json(200, self::ACCOUNT),
            default => self::json(200, json_encode(['target' => $request->getRequestTarget()], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)),
        };
    }

    /** @return list<Call> */
    public function calls(): array
    {
        /** @var list<Call> $calls */
        $calls = array_map(static fn (string $line): mixed => json_decode($line, true), is_file($this->file) ? file($this->file) ?: [] : []);

        return $calls;
    }

    /** @return list<Call> */
    public function to(string $path): array
    {
        return array_values(array_filter($this->calls(), static fn (array $call): bool => $call['path'] === $path));
    }

    private static function json(int $status, string $body, string $type = 'application/json'): PromiseInterface
    {
        return Create::promiseFor(new Response($status, ['Content-Type' => $type], $body));
    }
}
