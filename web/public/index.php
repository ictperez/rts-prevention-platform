<?php

declare(strict_types=1);

/**
 * Front controller.
 *
 * Everything is served from `public/`, so `src/`, `var/` and the database file
 * are not reachable over HTTP even on shared hosting where the document root is
 * a directory rather than a rule.
 */

// Under PHP's built-in development server, files under assets/ (the staff
// screens' font and logo) are served as they are, as .htaccess does on the
// host. Nothing else in public/ is a static file.
if (PHP_SAPI === 'cli-server') {
    $file = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    if (str_starts_with($file, '/assets/') && !str_contains($file, '..') && is_file(__DIR__ . $file)) {
        return false;
    }
}

require dirname(__DIR__) . '/vendor/autoload.php';

use Rts\Application\App;

// Configuration from the environment and the .env file beside public/.
// Absent configuration means SQLite under var/ and every gate closed.
try {
    $app = App::fromEnvironment(dirname(__DIR__));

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
} catch (\Throwable $e) {
    // The detail goes to the server's error log, never to the visitor: an
    // unauthenticated caller learns nothing about the installation (§19.4).
    error_log('rts: unhandled ' . $e::class . ': ' . $e->getMessage());
    $response = [
        'status' => 500,
        'body' => 'Something went wrong. The error has been logged.',
        'headers' => ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store'],
    ];
}

http_response_code($response['status']);
foreach ($response['headers'] as $name => $value) {
    header($name . ': ' . $value);
}
echo $response['body'];
