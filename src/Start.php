<?php

declare(strict_types=1);

namespace App;

/** What `composer start` calls. */
final class Start
{
    /**
     * Becomes the server, in place of Composer. As a program that Composer starts it would not hear a signal to stop: Composer keeps it to itself until
     * the program ends.
     */
    public static function server(): void
    {
        $arguments = in_array('--demo', (array) ($_SERVER['argv'] ?? []), true) ? ['--demo'] : [];
        pcntl_exec(PHP_BINARY, [__DIR__ . '/../bin/server.php', ...$arguments]);

        throw new \RuntimeException('The server did not start.');
    }
}
