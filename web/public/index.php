<?php

declare(strict_types=1);

/**
 * Front controller.
 *
 * Everything is served from `public/`, so `src/`, `var/` and the database file
 * are not reachable over HTTP even on shared hosting where the document root is
 * a directory rather than a rule.
 */

require dirname(__DIR__) . '/vendor/autoload.php';

use Rts\Application\App;

$app = App::forLocalDevelopment(dirname(__DIR__) . '/var/rts.sqlite');

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
// The raw body as well as $_POST: the gateway endpoints speak
// application/json, which never populates $_POST.
$response = $app->router()->dispatch(
    $_SERVER['REQUEST_METHOD'] ?? 'GET',
    $path,
    $_POST,
    $_SERVER,
    (string) file_get_contents('php://input'),
);

http_response_code($response['status']);
foreach ($response['headers'] as $name => $value) {
    header($name . ': ' . $value);
}
echo $response['body'];
