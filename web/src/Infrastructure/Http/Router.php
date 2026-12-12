<?php

declare(strict_types=1);

namespace Rts\Infrastructure\Http;

/**
 * A small router.
 *
 * Deliberately small. The MVP has a handful of read-mostly screens, and a
 * framework would bring a dependency tree, an upgrade cadence and a hosting
 * requirement none of them need. If this grows past what fits on one screen,
 * that is the signal to reconsider - not before.
 */
final class Router
{
    /** @var list<array{method:string,pattern:string,handler:callable}> */
    private array $routes = [];

    public function get(string $pattern, callable $handler): void
    {
        $this->routes[] = ['method' => 'GET', 'pattern' => $pattern, 'handler' => $handler];
    }

    public function post(string $pattern, callable $handler): void
    {
        $this->routes[] = ['method' => 'POST', 'pattern' => $pattern, 'handler' => $handler];
    }

    /**
     * Registers a route for **every** method.
     *
     * The gateway endpoints need this: contract §3 says a GET on a command
     * endpoint is 405 with an error envelope the device can parse, and a route
     * registered POST-only would fall through to the HTML 404 page instead.
     */
    public function any(string $pattern, callable $handler): void
    {
        $this->routes[] = ['method' => '*', 'pattern' => $pattern, 'handler' => $handler];
    }

    /**
     * The routing table, for the test that proves every operator screen
     * requires sign-in: an inventory is what catches the screen someone adds
     * next month without the wrapper.
     *
     * @return list<array{method:string,pattern:string}>
     */
    public function inventory(): array
    {
        return array_map(
            static fn (array $r): array => ['method' => $r['method'], 'pattern' => $r['pattern']],
            $this->routes,
        );
    }

    /**
     * @param array<string,mixed> $body the request body, passed to the handler
     *        as a second argument. Injected rather than read from `$_POST`
     *        inside a controller so the whole customer form - validation,
     *        rejection, the lot - is testable without a web server.
     * @param array<string,mixed> $server request metadata, third argument
     * @param string $rawBody the unparsed request body, fourth argument. The
     *        gateway API needs the bytes rather than PHP's form decoding: it
     *        speaks JSON, and `application/json` never populates `$_POST`.
     * @return array{status:int,body:string,headers:array<string,string>}
     */
    public function dispatch(
        string $method,
        string $path,
        array $body = [],
        array $server = [],
        string $rawBody = '',
    ): array {
        foreach ($this->routes as $route) {
            if ($route['method'] !== '*' && $route['method'] !== $method) {
                continue;
            }

            $regex = '#^' . preg_replace('#\{(\w+)\}#', '(?P<$1>[^/]+)', $route['pattern']) . '$#';
            if (preg_match($regex, $path, $matches) === 1) {
                $params = array_filter($matches, 'is_string', ARRAY_FILTER_USE_KEY);
                $result = ($route['handler'])($params, $body, $server, $rawBody);

                return is_array($result) ? $result : Response::html((string) $result);
            }
        }

        return Response::html(Template::render('not_found', ['path' => $path]), 404);
    }
}
