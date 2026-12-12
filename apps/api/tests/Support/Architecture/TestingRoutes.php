<?php

declare(strict_types=1);

namespace Tests\Support\Architecture;

use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route as RouteFacade;

/**
 * Rutas que declara `TestingServiceProvider` (DEC-147): se leen cargando su fichero de rutas en un enrutador aparte, de modo
 * que una ruta `api/_testing/*` registrada por otra vía no figura en la lista y la regla de rutas la rechaza.
 */
final class TestingRoutes
{
    /** @return list<string> «MÉTODO uri» de cada ruta del fichero */
    public static function declared(): array
    {
        $original = RouteFacade::getFacadeRoot();
        $fresh = new Router(app('events'), app());

        RouteFacade::swap($fresh);
        try {
            require base_path('tests/Fixtures/Http/routes.php');
        } finally {
            RouteFacade::swap($original);
        }

        $signatures = [];
        foreach ($fresh->getRoutes()->getRoutes() as $route) {
            /** @var Route $route */
            $signatures[] = ModuleRules::signature($route);
        }
        sort($signatures);

        return $signatures;
    }
}
