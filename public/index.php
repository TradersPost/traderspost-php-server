<?php

declare(strict_types=1);

use App\App;
use GuzzleHttp\Psr7\ServerRequest;

require __DIR__ . '/../vendor/autoload.php';

// An error goes to the log and not to the client, and without what was passed on, which can be a token.
ini_set('display_errors', '0');
ini_set('zend.exception_ignore_args', '1');
ini_set('default_mimetype', '');
header_remove('X-Powered-By');

// What has begun goes on when the caller gives up: a renewal that stops halfway ends the sign-in. Each call to TradersPost has a time limit of its own.
ignore_user_abort(true);
set_time_limit(0);

$method = $_SERVER['REQUEST_METHOD'] ?? null;
$target = $_SERVER['REQUEST_URI'] ?? null;
$body   = file_get_contents('php://input');

$request = new ServerRequest(is_string($method) ? $method : 'GET', '/', array_filter(apache_request_headers(), is_string(...)), $body === false ? '' : $body);
$answer  = App::fromEnvironment()->handle($request->withRequestTarget(is_string($target) ? $target : '/'));

foreach ($answer->getHeaders() as $name => $values) {
    header($name . ': ' . implode(', ', $values));
}

http_response_code($answer->getStatusCode());
echo $answer->getBody();
