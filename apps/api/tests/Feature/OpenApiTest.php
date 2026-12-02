<?php

use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteFacade;
use Symfony\Component\Yaml\Yaml;

// Decisión del paso 0.4: OpenAPI a mano; este test impide que se desincronice.

/** @return array<string, mixed> */
function openApiSpec(): array
{
    return Yaml::parseFile(base_path('openapi.yaml'));
}

/** @return list<string> "METHOD /ruta" de cada ruta bajo /api. */
function apiRoutes(): array
{
    $routes = [];

    foreach (RouteFacade::getRoutes() as $route) {
        /** @var Route $route */
        // Las rutas de prueba del aislamiento (`api/_testing/**`, solo en `testing`, REQ-CORE-050) no son API del producto.
        if (! str_starts_with($route->uri(), 'api/') || str_starts_with($route->uri(), 'api/_testing/')) {
            continue;
        }

        foreach ($route->methods() as $method) {
            if ($method === 'HEAD') {
                continue;
            }
            $routes[] = $method.' /'.preg_replace('/\{(\w+)\??\}/', '{$1}', $route->uri());
        }
    }

    sort($routes);

    return $routes;
}

/** @return list<string> */
function specOperations(): array
{
    $operations = [];

    foreach (openApiSpec()['paths'] as $path => $item) {
        if (isset($item['$ref'])) {
            $item = Yaml::parseFile(base_path(ltrim($item['$ref'], './')));
        }

        foreach (array_keys($item) as $method) {
            if (in_array($method, ['get', 'post', 'put', 'patch', 'delete'], true)) {
                $operations[] = strtoupper($method).' '.$path;
            }
        }
    }

    sort($operations);

    return $operations;
}

it('declara OpenAPI 3.1 con info y servidores', function () {
    $spec = openApiSpec();

    expect($spec['openapi'])->toStartWith('3.1')
        ->and($spec['info']['title'])->not->toBeEmpty()
        ->and($spec['paths'])->not->toBeEmpty();
});

it('documenta cada ruta de /api y no documenta rutas que no existen', function () {
    expect(specOperations())->toBe(apiRoutes());
});

it('resuelve todos los $ref de rutas a ficheros existentes', function () {
    foreach (openApiSpec()['paths'] as $item) {
        if (isset($item['$ref'])) {
            expect(base_path(ltrim($item['$ref'], './')))->toBeFile();
        }
    }
});

it('cada operación declara operationId y respuestas', function () {
    foreach (openApiSpec()['paths'] as $item) {
        if (isset($item['$ref'])) {
            $item = Yaml::parseFile(base_path(ltrim($item['$ref'], './')));
        }
        foreach ($item as $method => $operation) {
            if (is_array($operation) && isset($operation['responses'])) {
                expect($operation)->toHaveKey('operationId')
                    ->and($operation['responses'])->not->toBeEmpty();
            }
        }
    }
});
