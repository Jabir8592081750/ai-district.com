<?php
declare(strict_types=1);

namespace App\Core;

final class Router
{
    /** @var array<string, array<int, array{pattern:string, handler:callable, opts:array}>> */
    private array $routes = [];

    public function get(string $path, callable $handler, array $opts = []): void
    {
        $this->add('GET', $path, $handler, $opts);
    }

    public function post(string $path, callable $handler, array $opts = []): void
    {
        $this->add('POST', $path, $handler, $opts);
    }

    private function add(string $method, string $path, callable $handler, array $opts): void
    {
        $pattern = '#^' . preg_replace('#\{(\w+)\}#', '(?P<$1>[A-Za-z0-9_-]+)', $path) . '$#';
        $this->routes[$method][] = ['pattern' => $pattern, 'handler' => $handler, 'opts' => $opts];
    }

    public function dispatch(string $method, string $path): void
    {
        foreach ($this->routes[$method] ?? [] as $r) {
            if (!preg_match($r['pattern'], $path, $m)) {
                continue;
            }
            $params = array_filter($m, 'is_string', ARRAY_FILTER_USE_KEY);
            $opts = $r['opts'];

            if ($method === 'POST' && ($opts['csrf'] ?? true) && !Csrf::verify()) {
                http_response_code(419);
                Session::flash('error', 'Your form expired. Please try again.');
                View::redirect($_SERVER['HTTP_REFERER'] ?? '/');
            }
            if (($opts['auth'] ?? true) && !Auth::user()) {
                Session::put('intended', $path);
                View::redirect('/login');
            }
            if (isset($opts['guest']) && Auth::user()) {
                View::redirect('/');
            }
            if (isset($opts['module']) && !Auth::can($opts['module'], $opts['level'] ?? 'view')) {
                http_response_code(403);
                View::render('errors/403', ['title' => 'Access denied']);
                return;
            }
            ($r['handler'])($params);
            return;
        }
        http_response_code(404);
        View::render('errors/404', ['title' => 'Not found'], Auth::user() ? 'app' : 'guest');
    }
}
