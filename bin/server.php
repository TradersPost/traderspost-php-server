<?php

declare(strict_types=1);

// Starts the server. It goes on until it is told to stop: `composer start`, or `php bin/server.php` where a host runs it.

use App\App;
use App\Postgres;
use App\Settings;

require __DIR__ . '/../vendor/autoload.php';

$settings = Settings::fromEnvironment(demo: in_array('--demo', (array) ($_SERVER['argv'] ?? []), true));
$store = $settings->database === '' ? null : new Postgres($settings->database);
$store?->open();
// It has no access log: an address of a sign-in has a code in it.
echo "The server listens on http://{$settings->listen}\n";
(new App())->relay($settings, $store)->listen($settings->listen);
$store?->close();
