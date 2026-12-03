<?php

declare(strict_types=1);

/**
 * MedCare CRM - Minimal API router (PHP 8.3, no framework).
 *
 * Routes are registered in routes/routes.php:
 *   $router->get('/patients/{id}', [PatientController::class, 'show'], auth: true);
 *
 * Path parameters: "{name}" matches one numeric segment (ids are always positive ints),
 * and is passed to the handler as int in $params['name'].
 *
 * Handler signature: callable(array<string, int> $params): never   (it calls api_json()).
 *
 * auth: true (the default) runs require_api_login() before the handler, so a route is
 * protected unless it explicitly opts out.
 */

final class ApiRouter
{
    /** @var list<array{method: string, pattern: string, regex: string, handler: callable, auth: bool}> */
    private array $routes = [];

    public function get(string $pattern, callable $handler, bool $auth = true): void
    {
        $this->add('GET', $pattern, $handler, $auth);
    }

    public function post(string $pattern, callable $handler, bool $auth = true): void
    {
        $this->add('POST', $pattern, $handler, $auth);
    }

    public function add(string $method, string $pattern, callable $handler, bool $auth = true): void
    {
        // Quote the literal parts, then turn each quoted "\{name\}" into a named numeric group.
        $regex = preg_replace_callback(
            '~\\\\\{([a-z_]+)\\\\\}~',
            static fn (array $m): string => '(?P<' . $m[1] . '>[1-9][0-9]{0,17})',
            preg_quote($pattern, '#'),
        );

        $this->routes[] = [
            'method'  => strtoupper($method),
            'pattern' => $pattern,
            'regex'   => '#^' . $regex . '$#D',
            'handler' => $handler,
            'auth'    => $auth,
        ];
    }

    /**
     * Find and run the route for this request. 404 for an unknown path,
     * 405 (with an Allow header) for a known path with the wrong method.
     */
    public function dispatch(string $method, string $path): never
    {
        $method  = $method === 'HEAD' ? 'GET' : $method;
        $allowed = [];

        foreach ($this->routes as $route) {
            if (preg_match($route['regex'], $path, $m) !== 1) {
                continue;
            }

            if ($route['method'] !== $method) {
                $allowed[] = $route['method'];
                continue;
            }

            if ($route['auth']) {
                require_api_login();
            }

            $params = [];
            foreach ($m as $key => $value) {
                if (is_string($key)) {
                    $params[$key] = (int) $value;
                }
            }

            ($route['handler'])($params);

            // Handlers end with api_json()/api_error(); reaching here is a programming error.
            throw new LogicException('Route handler returned without a response: ' . $route['pattern']);
        }

        if ($allowed !== []) {
            header('Allow: ' . implode(', ', array_unique($allowed)));
            api_error(405, 'method_not_allowed', 'Method not allowed for this resource.');
        }

        api_error(404, 'route_not_found', 'No API route matches this path.');
    }

    /**
     * Registered routes, for GET /api (route index).
     *
     * @return list<array{method: string, path: string, auth: bool}>
     */
    public function describe(): array
    {
        return array_map(
            static fn (array $r): array => ['method' => $r['method'], 'path' => '/api' . $r['pattern'], 'auth' => $r['auth']],
            $this->routes,
        );
    }
}
