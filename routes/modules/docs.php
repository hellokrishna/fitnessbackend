<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;

// `php artisan nexis:openapi` writes an inventory of every endpoint and who may call it.
// Request and response schemas are not included.
Artisan::command('nexis:openapi', function () {
    $paths = [];
    foreach (Route::getRoutes() as $route) {
        if (! str_starts_with($route->uri(), 'api/v1/')) {
            continue;
        }
        $middleware = $route->gatherMiddleware();
        $role = collect($middleware)->first(fn ($m) => is_string($m) && str_starts_with($m, 'role:'));
        $path = '/'.str_replace('?}', '}', $route->uri());
        preg_match_all('/\{(\w+)\}/', $path, $params);
        foreach (array_diff($route->methods(), ['HEAD']) as $method) {
            $paths[$path][strtolower($method)] = [
                'summary' => class_basename((string) $route->getActionName()),
                'parameters' => array_map(fn ($p) => ['name' => $p, 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']], $params[1]),
                'security' => collect($middleware)->contains('auth:sanctum') ? [['session' => []]] : [],
                'x-roles' => $role ? explode(',', substr($role, 5)) : [],
                'responses' => ['default' => ['description' => 'JSON response']],
            ];
        }
    }
    ksort($paths);
    $file = base_path('../docs/api/openapi.json');
    @mkdir(dirname($file), 0777, true);
    file_put_contents($file, json_encode([
        'openapi' => '3.0.3',
        'info' => ['title' => 'Nexis Personal Trainer API', 'version' => '1.0'],
        'components' => ['securitySchemes' => ['session' => ['type' => 'apiKey', 'in' => 'cookie', 'name' => 'session']]],
        'paths' => $paths,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    $this->info(count($paths).' paths written to docs/api/openapi.json');
});
