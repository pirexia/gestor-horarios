<?php

declare(strict_types=1);

namespace App\Support\Modules;

use Illuminate\Support\ServiceProvider;

/**
 * Autodescubrimiento de módulos (skill `modulo-nuevo`).
 *
 * Cada módulo es un bounded context en `app/Modules/<Modulo>/` y publica su
 * `Infrastructure/<Modulo>ServiceProvider.php`. Este cargador solo descubre
 * esos proveedores; no ejecuta nada del módulo ni lee su contenido.
 *
 * Solo se aceptan clases que ya existen en el autoload y que extienden
 * `ServiceProvider`, así un fichero ajeno no se registra por error.
 */
final class ModuleLoader
{
    /**
     * @return list<class-string<ServiceProvider>>
     */
    public static function discover(string $modulesPath, string $namespace): array
    {
        $files = glob(rtrim($modulesPath, '/').'/*/Infrastructure/*ServiceProvider.php') ?: [];
        sort($files);

        $providers = [];

        foreach ($files as $file) {
            $module = basename(dirname($file, 2));
            $class = rtrim($namespace, '\\').'\\'.$module.'\\Infrastructure\\'.basename($file, '.php');

            if (class_exists($class) && is_subclass_of($class, ServiceProvider::class)) {
                $providers[] = $class;
            }
        }

        return $providers;
    }

    /**
     * Proveedores de los módulos de la aplicación, con la caché de producción
     * (`php artisan modules:cache`, que `optimize` ejecuta) si existe.
     *
     * @return list<class-string<ServiceProvider>>
     */
    public static function providers(string $basePath): array
    {
        $cache = $basePath.'/bootstrap/cache/modules.php';

        if (is_file($cache)) {
            /** @var list<class-string<ServiceProvider>> */
            return require $cache;
        }

        return self::discover($basePath.'/app/Modules', 'App\\Modules');
    }
}
