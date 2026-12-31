<?php

declare(strict_types=1);

namespace App;

use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;

/** An answer that says no, as TradersPost writes it. */
final class Refused extends RuntimeException
{
    public readonly ResponseInterface $answer;

    public function __construct(int $status, string $code, string $detail, ?Throwable $previous = null)
    {
        parent::__construct($detail, $status, $previous);

        $problem      = ['type' => 'about:blank', 'title' => $detail, 'status' => $status, 'code' => $code, 'detail' => $detail];
        $this->answer = new Response($status, ['Content-Type' => 'application/problem+json'], json_encode($problem, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }
}
