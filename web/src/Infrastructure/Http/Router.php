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
     * @return array{status:int,body:string,headers:array<string,string>}
     */
    public function dispatch(string $method, string $path): array
    {
        foreach ($this->routes as $route) {
            if ($route['method'] !== $method) {
                continue;
            }

            $regex = '#^' . preg_replace('#\{(\w+)\}#', '(?P<$1>[^/]+)', $route['pattern']) . '$#';
            if (preg_match($regex, $path, $matches) === 1) {
                $params = array_filter($matches, 'is_string', ARRAY_FILTER_USE_KEY);
                $result = ($route['handler'])($params);

                return is_array($result) ? $result : Response::html((string) $result);
            }
        }

        return Response::html(Template::render('not_found', ['path' => $path]), 404);
    }
}
