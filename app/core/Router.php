<?php
class Router {
    public function __construct(private array $routes) {}
    public function dispatch(string $uri): void {
        $path = parse_url($uri, PHP_URL_PATH) ?: '/';
        if (BASE_URL !== '' && str_starts_with($path, BASE_URL)) $path = substr($path, strlen(BASE_URL));
        $path = '/' . trim($path, '/');
        if ($path === '/index.php') $path = '/';
        if (!isset($this->routes[$path])) {
            http_response_code(404);
            echo '<h1>404 - Page not found</h1>';
            return;
        }
        [$class, $method] = $this->routes[$path];
        (new $class())->$method();
    }
}
