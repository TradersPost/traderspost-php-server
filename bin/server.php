<?php

declare(strict_types=1);

// Starts the server that comes with PHP, for this computer. On the internet, let PHP-FPM run public/index.php, with the same environment.

$host = getenv('HOST') ?: '127.0.0.1';
$port = getenv('PORT') ?: '8000';

// With --demo it talks to the pretend TradersPost server that `npm run demo` of the client starts.
if (in_array('--demo', (array) ($_SERVER['argv'] ?? []), true) && ! getenv('TRADERSPOST_BASE_URL')) {
    putenv('TRADERSPOST_BASE_URL=http://127.0.0.1:8898');
}

// Calls can come together, so it takes more than one process.
if (! getenv('PHP_CLI_SERVER_WORKERS')) {
    putenv('PHP_CLI_SERVER_WORKERS=8');
}

$free = @stream_socket_server("tcp://{$host}:{$port}", $_, $why);

if ($free === false) {
    fwrite(STDERR, "The server cannot listen on http://{$host}:{$port}: {$why}\n");
    exit(1);
}

fclose($free);
echo "The server listens on http://{$host}:{$port}\n";

// PHP does not stop its workers when it is stopped. So it runs in a group of its own with a guard, which ends the whole group: when this process is told
// to stop, and also when it was killed.
$here  = posix_getpid();
$guard = pcntl_fork();
pcntl_async_signals(true);

if ($guard !== 0) {
    foreach ([SIGINT, SIGTERM, SIGHUP] as $signal) {
        pcntl_signal($signal, static fn (): bool => posix_kill($guard, SIGTERM), false);
    }

    // A signal interrupts the waiting.
    do {
        $ended = pcntl_waitpid($guard, $status);
    } while ($ended !== $guard);

    exit(is_int($status) && pcntl_wifexited($status) ? pcntl_wexitstatus($status) : 1);
}

$stopped = false;
pcntl_signal(SIGTERM, static function () use (&$stopped): void {
    $stopped = true;
});
posix_setpgid(0, 0);

// Quiet, as it would write each address, and that of a sign-in has a code in it. Your errors still come through, in a channel of their own.
$server = proc_open(
    [PHP_BINARY, '-q', '-d', 'log_errors=1', '-d', 'error_log=/dev/fd/3', '-S', "{$host}:{$port}", '-t', __DIR__ . '/../public', __DIR__ . '/../public/index.php'],
    [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w'], 3 => ['file', 'php://stderr', 'w']],
    $pipes,
);

if ($server === false) {
    exit(1);
}

while (! $stopped && posix_getppid() === $here && proc_get_status($server)['running']) {
    usleep(100_000);
}

// With this signal each worker finishes what it has begun.
pcntl_signal(SIGINT, SIG_IGN);
posix_kill(0, SIGINT);
exit(max(0, proc_close($server)));
