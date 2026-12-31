<?php

declare(strict_types=1);

namespace App\Tests;

use App\App;
use GuzzleHttp\Client as Http;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\ServerRequest;
use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface as Answer;
use TradersPost\OAuth\OAuth;

final class GateTest extends TestCase
{
    private const string HERE = 'http://server.test';
    private const string CLIENT = 'com.example.app://signed-in';
    private const string VERIFIER = 'vvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvv';

    private string $folder;
    private FakeTradersPost $fake;

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir() . '/gate-' . bin2hex(random_bytes(8));
        $this->fake   = new FakeTradersPost($this->folder . '/calls');
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->folder . '/*') ?: []);
        rmdir($this->folder);
    }

    public function testTheClientGetsATokenOfThisServerAndNeverOneOfTradersPost(): void
    {
        $back = $this->comeBack(['code' => 'tp-code']);
        self::assertStringStartsWith(self::CLIENT . '?', $back->getHeaderLine('Location'));
        self::assertSame(['mine', self::HERE], [self::query($back)['state'], self::query($back)['iss']]);
        $answer = $this->take(self::query($back)['code']);
        self::assertStringNotContainsString('access-1', (string) $answer->getBody());
        self::assertStringNotContainsString('refresh', (string) $answer->getBody());

        $token = self::body($answer)['access_token'];
        self::assertSame(FakeTradersPost::ACCOUNT, (string) $this->get('/v1/account', $token)->getBody());
        self::assertSame('{"hello":"Test account"}', (string) $this->get('/hello', $token)->getBody());
        self::assertSame(['Bearer access-1', 'Bearer access-1'], $this->tokensSent());
    }

    public function testASignInOnlyGoesBackToTheClient(): void
    {
        foreach (['https://evil.test/', 'com.example.app://other', 'http://localhost.evil.test/', 'http://localhost/x', ''] as $address) {
            self::assertSame(400, $this->ask($address)->getStatusCode(), $address);
        }

        self::assertSame(302, $this->ask('http://localhost:8081')->getStatusCode());
    }

    public function testItNeverAsksForRealMoney(): void
    {
        $asked = self::query($this->ask(scope: 'read:account write:trading:live write:trading:paper'));
        self::assertSame('read:account write:trading:paper', $asked['scope']);
    }

    public function testACodeWorksOnceAndOnlyForWhoAsked(): void
    {
        $code = self::query($this->comeBack(['code' => 'tp-code']))['code'];
        self::assertSame(['error' => 'invalid_grant'], self::body($this->take($code, str_repeat('w', 43))));
        $code = self::query($this->comeBack(['code' => 'tp-code']))['code'];
        self::assertSame(200, $this->take($code)->getStatusCode());
        self::assertSame(400, $this->take($code)->getStatusCode());
    }

    public function testThePersonCanSayNo(): void
    {
        self::assertSame('access_denied', self::query($this->comeBack(['error' => 'access_denied']))['error']);
        self::assertSame(400, $this->get('/oauth/back?state=invented&code=x')->getStatusCode());
    }

    public function testASignInWithoutAnAnswerGoesBackToTheClient(): void
    {
        $this->fake->answers = false;
        $answer              = self::query($this->comeBack(['code' => 'tp-code']));
        self::assertSame(['mine', 'server_error'], [$answer['state'], $answer['error']]);
    }

    public function testOnlyAllowedCallsArePassedOn(): void
    {
        self::assertSame(401, $this->get('/v1/account')->getStatusCode());
        self::assertSame(401, $this->get('/hello', 'invented')->getStatusCode());
        $token  = $this->signIn();
        $target = '/v1/connection-accounts/abc/positions/BTC%2FUSD?cursor=a%2Fb&limit=5';
        self::assertSame(['target' => $target], self::body($this->get($target, $token)));
        $before = count($this->fake->calls());

        foreach ([['POST', '/v1/connection-accounts/abc/orders'], ['DELETE', '/v1/strategies/abc'], ['GET', '/v1/%2e%2e/oauth/token'], ['GET', '/v1//evil']] as [$method, $target]) {
            self::assertSame(403, $this->call($method, $target, $token)->getStatusCode(), $target);
        }

        self::assertCount($before, $this->fake->calls());
    }

    public function testACallIsSentOnceEvenWithoutAnAnswer(): void
    {
        $token               = $this->signIn();
        $this->fake->answers = false;
        $answer              = $this->call('POST', '/v1/streaming/sessions', $token, '{"stream":"market"}', ['Idempotency-Key' => 'one']);
        self::assertSame([504, 'no_answer'], [$answer->getStatusCode(), self::body($answer)['code']]);
        $sent = $this->fake->to('/v1/streaming/sessions');
        self::assertCount(1, $sent);
        self::assertSame(['one', '{"stream":"market"}'], [$sent[0]['headers']['idempotency-key'], $sent[0]['body']]);
    }

    public function testCallsThatComeTogetherShareOneRenewal(): void
    {
        $this->fake->lasts        = 30;
        $token                    = $this->signIn();
        $this->fake->lasts        = 3600;
        $this->fake->renewalTakes = 100_000;
        $processes                = [];

        for ($i = 0; $i < 5; ++$i) {
            $process = pcntl_fork();

            if ($process === 0) {
                // It ends with a signal, so that nothing of PHPUnit runs in it.
                posix_kill(posix_getpid(), $this->get('/v1/account', $token)->getStatusCode() === 200 ? SIGKILL : SIGTERM);
            }

            $processes[] = $process;
        }

        foreach ($processes as $process) {
            pcntl_waitpid($process, $status);
            self::assertTrue(is_int($status) && pcntl_wtermsig($status) === SIGKILL);
        }

        self::assertCount(2, $this->fake->to('/oauth/token'));
        self::assertSame(array_fill(0, 5, 'Bearer access-2'), $this->tokensSent());
    }

    public function testARefreshTokenIsNeverSentTwice(): void
    {
        $this->fake->lasts   = 30;
        $token               = $this->signIn();
        $this->fake->answers = false;
        self::assertSame(504, $this->get('/v1/account', $token)->getStatusCode());
        $this->fake->answers = true;
        self::assertSame(401, $this->get('/v1/account', $token)->getStatusCode());
        self::assertCount(2, $this->fake->to('/oauth/token'));
    }

    public function testARefusedRenewalEndsTheSignIn(): void
    {
        $this->fake->lasts = 30;

        foreach (['/hello', '/v1/account'] as $target) {
            $token                      = $this->signIn();
            $this->fake->refusesRenewal = 400;
            $refused                    = $this->get($target, $token)->getStatusCode();
            $this->fake->refusesRenewal = null;
            self::assertSame([401, 401], [$refused, $this->get($target, $token)->getStatusCode()], $target);
        }
    }

    public function testARenewalThatWasRefusedForNowIsTriedAgain(): void
    {
        $this->fake->lasts          = 30;
        $token                      = $this->signIn();
        $this->fake->refusesRenewal = 429;
        self::assertSame(504, $this->get('/v1/account', $token)->getStatusCode());
        $this->fake->refusesRenewal = null;
        self::assertSame(200, $this->get('/v1/account', $token)->getStatusCode());
    }

    public function testSigningOutEndsItAtTradersPostToo(): void
    {
        $token = $this->signIn();
        self::assertSame(200, $this->call('POST', '/oauth/revoke', body: http_build_query(['token' => $token]))->getStatusCode());
        self::assertStringContainsString('refresh-1', $this->fake->to('/oauth/revoke')[0]['body']);
        self::assertSame(401, $this->get('/v1/account', $token)->getStatusCode());
    }

    public function testWhatTradersPostRefusesIsRefusedHereToo(): void
    {
        $token             = $this->signIn();
        $this->fake->ended = true;

        foreach (['/hello', '/v1/account'] as $target) {
            $answer = $this->get($target, $token);
            self::assertSame([401, 'application/problem+json'], [$answer->getStatusCode(), $answer->getHeaderLine('Content-Type')], $target);
        }
    }

    public function testItRegistersAgainBeforeTradersPostForgetsIt(): void
    {
        $this->signIn();
        $token = $this->signIn();
        self::assertCount(1, $this->fake->to('/oauth/register'));
        new PDO('sqlite:' . $this->folder . '/state.sqlite')->exec('UPDATE registered SET ends = 0');
        $this->signIn();
        $this->signIn();
        self::assertCount(2, $this->fake->to('/oauth/register'));
        self::assertSame(200, $this->get('/v1/account', $token)->getStatusCode());
    }

    public function testTheFileAloneOpensNothing(): void
    {
        $this->ask();
        $token = $this->signIn();
        $file  = $this->folder . '/state.sqlite';
        $kept  = (string) file_get_contents($file);

        foreach ([$token, 'access-1', 'refresh-1', 'verifier', self::CLIENT] as $secret) {
            self::assertStringNotContainsString($secret, $kept);
        }

        self::assertSame(0600, (int) fileperms($file) & 0777);
    }

    public function testATokenOnlyGoesToTheServerItCameFrom(): void
    {
        $token = $this->signIn();
        self::assertSame(401, $this->call('GET', '/v1/account', $token, api: 'https://other.test')->getStatusCode());
    }

    /**
     * Each call has an app of its own, as in PHP: only the folder stays.
     *
     * @param array<string, string> $headers
     */
    private function call(string $method, string $target, ?string $token = null, string $body = '', array $headers = [], string $api = 'https://api.test'): Answer
    {
        $http = new Http(['handler' => HandlerStack::create($this->fake)]);
        $app  = new App($api, self::HERE, [self::CLIENT, 'http://localhost/'], $http, $this->folder);

        if ($token !== null) {
            $headers['Authorization'] = 'Bearer ' . $token;
        }

        return $app->handle(new ServerRequest($method, '/', $headers, $body)->withRequestTarget($target));
    }

    private function get(string $target, ?string $token = null): Answer
    {
        return $this->call('GET', $target, $token);
    }

    private function ask(string $address = self::CLIENT, string $scope = 'read:account'): Answer
    {
        return $this->get('/oauth/authorize?' . http_build_query([
            'redirect_uri' => $address,
            'state' => 'mine',
            'scope' => $scope,
            'code_challenge' => OAuth::codeChallenge(self::VERIFIER),
            'code_challenge_method' => 'S256',
        ]));
    }

    /** @param array<string, string> $answer */
    private function comeBack(array $answer): Answer
    {
        $asked = self::query($this->ask());

        return $this->get('/oauth/back?' . http_build_query(['state' => $asked['state'], 'iss' => 'https://api.test'] + $answer));
    }

    private function take(string $code, string $verifier = self::VERIFIER): Answer
    {
        return $this->call('POST', '/oauth/token', body: http_build_query(['code' => $code, 'redirect_uri' => self::CLIENT, 'code_verifier' => $verifier]));
    }

    private function signIn(): string
    {
        return self::body($this->take(self::query($this->comeBack(['code' => 'tp-code']))['code']))['access_token'];
    }

    /** @return list<string> */
    private function tokensSent(): array
    {
        return array_map(static fn (array $call): string => $call['headers']['authorization'], $this->fake->to('/v1/account'));
    }

    /** @return array<string, string> */
    private static function query(Answer $answer): array
    {
        parse_str((string) parse_url($answer->getHeaderLine('Location'), PHP_URL_QUERY), $query);

        /** @var array<string, string> $query */
        return $query;
    }

    /** @return array<string, string> */
    private static function body(Answer $answer): array
    {
        /** @var array<string, string> $body */
        $body = json_decode((string) $answer->getBody(), true, flags: JSON_THROW_ON_ERROR);

        return $body;
    }
}
