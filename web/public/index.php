<?php

declare(strict_types=1);

/**
 * Front controller.
 *
 * Everything is served from `public/`, so `src/`, `var/` and the database file
 * are not reachable over HTTP even on shared hosting where the document root is
 * a directory rather than a rule.
 */

// The staff screens' font and logo (assets/) are served from here as well as
// by the web server. On Hostinger the subdomain's folder holds only a small
// index.php that loads this one, so a request for /assets/... is not a real
// file there and arrives here instead. Only plain names of files that exist in
// assets/, with a known type, are served.
$assetPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
// Browsers ask for /favicon.ico on their own; answer with the PNG icon.
if ($assetPath === '/favicon.ico') {
    $assetPath = '/assets/favicon-32.png';
}
if (str_starts_with($assetPath, '/assets/')) {
    $assetTypes = ['png' => 'image/png', 'svg' => 'image/svg+xml', 'js' => 'text/javascript; charset=utf-8', 'woff2' => 'font/woff2', 'txt' => 'text/plain; charset=utf-8'];
    $assetName = substr($assetPath, strlen('/assets/'));
    $assetFile = __DIR__ . '/assets/' . $assetName;
    $assetType = $assetTypes[pathinfo($assetName, PATHINFO_EXTENSION)] ?? null;
    if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $assetName) === 1 && $assetType !== null && is_file($assetFile)) {
        if (PHP_SAPI === 'cli-server' && str_starts_with((string) ($_SERVER['REQUEST_URI'] ?? ''), '/assets/')) {
            return false;
        }
        header('Content-Type: ' . $assetType);
        header('Content-Length: ' . (string) filesize($assetFile));
        header('Cache-Control: public, max-age=604800');
        header('X-Content-Type-Options: nosniff');
        // An SVG opened on its own is a document: let it run nothing.
        header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'");
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
            readfile($assetFile);
        }
        exit;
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
