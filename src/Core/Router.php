<?php
declare(strict_types=1);

namespace ChorFile\Core;

/**
 * Schlanke, instanzbasierte PHP-8-Router-Klasse.
 * Unterstützt HTTP-Methoden, benannte Parameter ({id}), echte 404/405-Antworten und HEAD auf GET.
 */
final class Router
{
    /** @var list<array{methods:string[], regex:string, handler:callable}> */
    private array $routes = [];

    /** @var callable|null */
    private $notFoundHandler = null;

    /** @var callable|null */
    private $methodNotAllowedHandler = null;

    public function get(string $pattern, callable $handler): self
    {
        return $this->add(['GET', 'HEAD'], $pattern, $handler);
    }

    public function post(string $pattern, callable $handler): self
    {
        return $this->add(['POST'], $pattern, $handler);
    }

    /** @param string[] $methods */
    public function add(array $methods, string $pattern, callable $handler): self
    {
        $normalized = '/' . trim($pattern, '/');
        // Benannte Platzhalter {id} oder {id:\d+} sicher in Regex umwandeln
        $quoted = preg_quote($normalized, '#');
        $regex = preg_replace_callback(
            '#\\\\\{([a-zA-Z_][a-zA-Z0-9_]*)(?:\\\\:([^}]+))?\\\\\}#',
            static function (array $m): string {
                $constraint = isset($m[2]) ? stripslashes($m[2]) : '[^/]+';
                return '(?P<' . $m[1] . '>' . $constraint . ')';
            },
            $quoted
        );

        $this->routes[] = [
            'methods' => array_map('strtoupper', $methods),
            'regex'   => '#^' . $regex . '$#u',
            'handler' => $handler,
        ];
        return $this;
    }

    public function onNotFound(callable $handler): self
    {
        $this->notFoundHandler = $handler;
        return $this;
    }

    public function onMethodNotAllowed(callable $handler): self
    {
        $this->methodNotAllowedHandler = $handler;
        return $this;
    }

    public function dispatch(Request $request): void
    {
        $allowedMethods = [];

        foreach ($this->routes as $route) {
            if (!preg_match($route['regex'], $request->path, $matches)) {
                continue;
            }
            if (in_array($request->method, $route['methods'], true)) {
                $params = array_filter($matches, static fn($k): bool => is_string($k), ARRAY_FILTER_USE_KEY);
                ($route['handler'])($request, $params);
                return;
            }
            $allowedMethods = array_merge($allowedMethods, $route['methods']);
        }

        if ($allowedMethods !== []) {
            $allowed = array_values(array_unique($allowedMethods));
            header('Allow: ' . implode(', ', $allowed));
            if ($this->methodNotAllowedHandler !== null) {
                ($this->methodNotAllowedHandler)($request, $allowed);
                return;
            }
            Response::text('Method Not Allowed', 405);
        }

        if ($this->notFoundHandler !== null) {
            ($this->notFoundHandler)($request);
            return;
        }
        Response::text('Not Found', 404);
    }
}
