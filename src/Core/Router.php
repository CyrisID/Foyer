<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Kleiner Front-Controller-Router. Routen werden als Muster mit benannten
 * Platzhaltern registriert, etwa /media/{id}/units.
 */
final class Router
{
    /** @var list<array{method:string, regex:string, names:list<string>, handler:callable}> */
    private array $routes = [];

    public function __construct(private readonly string $urlBase = '')
    {
    }

    public function get(string $pattern, callable $handler): void
    {
        $this->add('GET', $pattern, $handler);
    }

    public function post(string $pattern, callable $handler): void
    {
        $this->add('POST', $pattern, $handler);
    }

    private function add(string $method, string $pattern, callable $handler): void
    {
        $names = [];

        $regex = preg_replace_callback(
            '/\{([a-z_]+)\}/i',
            static function (array $match) use (&$names): string {
                $names[] = $match[1];

                return '([^/]+)';
            },
            $pattern
        );

        $this->routes[] = [
            'method'  => $method,
            'regex'   => '#^' . $regex . '$#',
            'names'   => $names,
            'handler' => $handler,
        ];
    }

    /** @return array{handler:callable, params:array<string,string>}|null */
    public function match(string $method, string $uri): ?array
    {
        $path = parse_url($uri, PHP_URL_PATH) ?: '/';

        if ($this->urlBase !== '' && str_starts_with($path, $this->urlBase)) {
            $path = substr($path, strlen($this->urlBase));
        }

        $path = '/' . trim($path, '/');

        foreach ($this->routes as $route) {
            if ($route['method'] !== $method) {
                continue;
            }

            if (preg_match($route['regex'], $path, $matches) === 1) {
                array_shift($matches);

                return [
                    'handler' => $route['handler'],
                    'params'  => array_combine($route['names'], $matches),
                ];
            }
        }

        return null;
    }
}
