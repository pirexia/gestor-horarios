<?php

declare(strict_types=1);

namespace Tests\Support\Architecture;

use App\Support\Modules\DescribesModule;
use App\Support\Modules\ModuleLoader;
use App\Support\Modules\ModuleRegistry;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route as RouteFacade;
use Throwable;

/**
 * Reglas de arquitectura de módulos del paso 0.10 (REQ-CORE-907 a 910). Funciones puras sobre ficheros y rutas: reciben las
 * raíces de módulo y devuelven la lista de violaciones, de modo que la misma regla se aplica al código real y a las sondas
 * temporales de los controles positivos (patrón de REQ-CORE-055). Una lista vacía es «cumple».
 */
final class ModuleRules
{
    /**
     * Excepciones de la frontera entre módulos (DEC-136): lista cerrada y VACÍA. Ampliarla exige aprobación del usuario.
     *
     * @var list<string>
     */
    public const BOUNDARY_EXCEPTIONS = [];

    /** Rutas públicas de `routes/api.php` (DEC-142, ADR-001 §3): lista cerrada. */
    public const PUBLIC_ROUTES = ['GET api/health'];

    /** Prefijo de las rutas de *fixture* exentas de `permission:` (DEC-147). */
    public const TESTING_PREFIX = 'api/_testing/';

    // ---------------------------------------------------------------- REQ-CORE-908 · frontera

    /**
     * @param  list<ModuleSet>  $sets  todas las raíces de módulo (el universo de módulos)
     * @param  list<string>  $coreFiles  ficheros del núcleo (todo `app/` salvo `app/Modules`), que no pueden usar ningún módulo
     * @return list<string>
     */
    public static function boundary(array $sets, array $coreFiles = []): array
    {
        $violations = [];

        foreach ($sets as $set) {
            foreach ($set->modules() as $module) {
                foreach (phpFilesUnder($set->root.'/'.$module) as $file) {
                    foreach (SourceScan::usesOf($file) as $use) {
                        $problem = self::boundaryProblem($sets, $set->namespaceOf($module), $use);
                        if ($problem !== null) {
                            $violations[] = self::relative($file).': '.$use.' ('.$problem.')';
                        }
                    }
                }
            }
        }

        foreach ($coreFiles as $file) {
            foreach (SourceScan::usesOf($file) as $use) {
                if (self::moduleOf($sets, $use) !== null) {
                    $violations[] = self::relative($file).': '.$use.' (el núcleo no usa módulos)';
                }
            }
        }

        sort($violations);

        return $violations;
    }

    /** @param  list<ModuleSet>  $sets */
    private static function boundaryProblem(array $sets, string $ownNamespace, string $use): ?string
    {
        if (in_array($use, self::BOUNDARY_EXCEPTIONS, true)) {
            return null;
        }

        foreach (['App\\Http', 'App\\Providers'] as $forbidden) {
            if ($use === $forbidden || str_starts_with($use, $forbidden.'\\')) {
                return 'un módulo no usa '.$forbidden;
            }
        }

        $owner = self::moduleOf($sets, $use);

        if ($owner === null) {
            return str_starts_with($use, 'Tests\\') ? 'un módulo no usa Tests\\' : null;
        }

        if ($owner === $ownNamespace) {
            return null;
        }

        // Superficie pública de otro módulo: todo `Domain` salvo `Domain\Models` (DEC-136).
        $public = str_starts_with($use, $owner.'\\Domain\\') && ! str_starts_with($use, $owner.'\\Domain\\Models\\');

        return $public ? null : 'fuera de la superficie pública de '.$owner;
    }

    /**
     * Espacio de nombres del módulo al que pertenece una clase, o `null` si no es de ningún módulo.
     *
     * @param  list<ModuleSet>  $sets
     */
    public static function moduleOf(array $sets, string $class): ?string
    {
        foreach ($sets as $set) {
            $prefix = $set->namespace.'\\';
            if (str_starts_with($class, $prefix)) {
                $module = explode('\\', substr($class, strlen($prefix)))[0];

                return $set->namespaceOf($module);
            }
        }

        return null;
    }

    // ---------------------------------------------------------------- REQ-CORE-909 · propiedad de tablas

    /**
     * @param  list<ModuleSet>  $sets
     * @param  array<string, string>  $owners  tabla => espacio de nombres del módulo que la declara
     * @return list<string>
     */
    public static function tables(array $sets, array $owners): array
    {
        $violations = [];

        foreach ($sets as $set) {
            foreach ($set->modules() as $module) {
                $self = $set->namespaceOf($module);

                foreach (phpFilesUnder($set->root.'/'.$module) as $file) {
                    $source = (string) file_get_contents($file);

                    // Modelo: su tabla debe estar declarada por este mismo módulo.
                    if (preg_match('/class\s+\w+\s+extends\s+[\w\\\\]*Model\b/', $source) === 1
                        && preg_match('/\$table\s*=\s*[\'"]([a-z_][a-z0-9_]*)[\'"]/', $source, $table) === 1) {
                        $owner = $owners[$table[1]] ?? null;
                        if ($owner !== $self) {
                            $violations[] = self::relative($file).': el modelo mapea «'.$table[1].'», declarada por '.($owner ?? 'nadie');
                        }
                    }

                    // Migración: no crea ni altera tablas de otro módulo (la FK sí se permite).
                    if (str_contains($file, '/Database/migrations/')) {
                        foreach (self::migrationTables($source) as $name) {
                            $owner = $owners[$name] ?? null;
                            if ($owner !== null && $owner !== $self) {
                                $violations[] = self::relative($file).': la migración toca «'.$name.'», de '.$owner;
                            }
                        }
                    }
                }
            }
        }

        sort($violations);

        return $violations;
    }

    /** @return list<string> tablas que una migración crea, altera o borra (primer argumento de `create`, `table`, `drop`…) */
    private static function migrationTables(string $source): array
    {
        preg_match_all('/(?:::|->)\s*(?:create|createPartitioned|table|drop|dropIfExists|partition|rename)\(\s*[\'"]([a-z_][a-z0-9_]*)[\'"]/', $source, $matches);

        return array_values(array_unique($matches[1]));
    }

    // ---------------------------------------------------------------- REQ-CORE-910 · estructura y registro

    /**
     * @param  list<string>  $languages  directorios de idioma del registro (`config/locales.php`)
     * @return list<string>
     */
    public static function structure(ModuleSet $set, array $languages): array
    {
        $violations = [];
        $providers = ModuleLoader::discover($set->root, $set->namespace);

        foreach ($set->modules() as $module) {
            if (in_array($module, $set->structureExempt, true)) {
                continue;
            }

            $provider = $set->namespaceOf($module).'\\Infrastructure\\'.$module.'ServiceProvider';
            $code = strtolower($module);

            if (! in_array($provider, $providers, true)) {
                $violations[] = $module.': sin proveedor descubrible (Infrastructure/'.$module.'ServiceProvider.php)';
            } else {
                $descriptor = self::descriptorOf($provider);
                if ($descriptor === null) {
                    $violations[] = $module.': el proveedor no implementa DescribesModule (sin descriptor)';
                } elseif (ucfirst(strtolower($descriptor)) !== $module) {
                    $violations[] = $module.': el código del descriptor «'.$descriptor.'» no corresponde al directorio';
                } else {
                    $code = strtolower($descriptor);
                }
            }

            foreach ($languages as $directory) {
                if (! is_file($set->langPath.'/'.$directory.'/'.$code.'.php')) {
                    $violations[] = $module.': falta el fichero de idioma '.$directory.'/'.$code.'.php';
                }
            }

            foreach (phpFilesUnder($set->root.'/'.$module) as $file) {
                if (preg_match('/class\s+\w+\s+extends\s+[\w\\\\]*Model\b/', (string) file_get_contents($file)) === 1
                    && ! str_contains($file, '/'.$module.'/Domain/Models/')) {
                    $violations[] = $module.': modelo fuera de Domain/Models/ ('.self::relative($file).')';
                }
            }

            if (phpFilesUnder($set->testsPath.'/'.$module) === []) {
                $violations[] = $module.': sin tests en tests/Feature/'.$module.'/';
            }
        }

        sort($violations);

        return $violations;
    }

    /** Código del descriptor que expone un proveedor, o `null` si no implementa el contrato. */
    private static function descriptorOf(string $provider): ?string
    {
        if (! is_subclass_of($provider, DescribesModule::class)) {
            return null;
        }

        try {
            return (new $provider(app()))->moduleDescriptor()->code();
        } catch (Throwable) {
            return null;
        }
    }

    // ---------------------------------------------------------------- REQ-CORE-907 · rutas

    /**
     * @param  iterable<Route>  $routes
     * @param  array<string, bool>  $modules  espacio de nombres del módulo => esencial
     * @param  array<string, string>  $codes  espacio de nombres del módulo => código
     * @param  list<string>  $testingDeclared  rutas («MÉTODO uri») que declara `TestingServiceProvider`
     * @param  list<ModuleSet>  $sets
     * @return list<string>
     */
    public static function routes(iterable $routes, array $sets, array $modules, array $codes, array $testingDeclared, array $publicRoutes = self::PUBLIC_ROUTES): array
    {
        $violations = [];
        $fileOwners = self::routeFileOwners($sets, $violations);

        foreach ($routes as $route) {
            $signature = self::signature($route);

            // Middleware EFECTIVO (M-1): el de la ruta más el del controlador, y una ruta que excluye middleware
            // (`withoutMiddleware`) no se admite: podría quitar `permission` o `module-enabled` sin que el texto lo muestre.
            $middleware = array_values(array_filter($route->gatherMiddleware(), 'is_string'));
            $permission = self::indexOf($middleware, 'permission');
            $enabled = self::indexOf($middleware, 'module-enabled');

            // Módulo dueño (M-3): el del fichero que registra la ruta, y solo si no consta, el de su controlador. Así una ruta
            // con *closure* en el `routes.php` de un módulo no esencial no escapa de `module-enabled`.
            $controller = $route->getControllerClass();
            $owner = $fileOwners[$signature] ?? ($controller === null ? null : self::moduleOf($sets, ltrim($controller, '\\')));
            $enabledCode = $enabled === null ? null : substr($middleware[$enabled], strlen('module-enabled:'));

            if (in_array($signature, $publicRoutes, true)) {
                continue;
            }

            if ($route->excludedMiddleware() !== []) {
                $violations[] = $signature.': la ruta excluye middleware (withoutMiddleware), que no se admite';
            }

            if ($permission === null) {
                $exempt = str_starts_with($route->uri(), self::TESTING_PREFIX) && in_array($signature, $testingDeclared, true);
                if (! $exempt) {
                    $violations[] = $signature.': sin permission: (y no es una ruta de prueba declarada por TestingServiceProvider)';
                }

                continue;
            }

            $problem = self::permissionProblem($middleware[$permission], $owner === null ? null : strtolower($codes[$owner] ?? basename(str_replace('\\', '/', $owner))));
            if ($problem !== null) {
                $violations[] = $signature.': '.$problem;
            }

            if ($enabledCode !== null) {
                if (! in_array($enabledCode, $codes, true)) {
                    $violations[] = $signature.': module-enabled:'.$enabledCode.' no es el código de ningún módulo';
                } elseif ($owner !== null && ($codes[$owner] ?? null) !== $enabledCode) {
                    $violations[] = $signature.': module-enabled:'.$enabledCode.' no es el módulo de su ruta ('.($codes[$owner] ?? $owner).')';
                }
            }

            if ($owner !== null && ($modules[$owner] ?? true) === false) {
                if ($enabled === null || $enabledCode !== ($codes[$owner] ?? null)) {
                    $violations[] = $signature.': módulo no esencial sin module-enabled:'.($codes[$owner] ?? $owner);
                } elseif ($enabled > $permission) {
                    $violations[] = $signature.': module-enabled va después de permission';
                }
            }
        }

        sort($violations);

        return $violations;
    }

    /**
     * Esencialidad y código por módulo registrado, en el formato de {@see routes()}.
     *
     * @param  list<ModuleSet>  $sets
     * @return array{0: array<string, bool>, 1: array<string, string>} [espacio de nombres => esencial, espacio de nombres => código]
     */
    public static function registryMaps(ModuleRegistry $registry, array $sets): array
    {
        $essential = [];
        $codes = [];
        foreach ($registry->all() as $code => $descriptor) {
            foreach ($sets as $set) {
                $namespace = $set->namespaceOf(ucfirst(strtolower($code)));
                if (is_dir($set->root.'/'.ucfirst(strtolower($code)))) {
                    $essential[$namespace] = $descriptor->essential();
                    $codes[$namespace] = $code;
                }
            }
        }

        return [$essential, $codes];
    }

    public static function signature(Route $route): string
    {
        $methods = array_values(array_diff($route->methods(), ['HEAD']));

        return implode('|', $methods).' '.$route->uri();
    }

    /**
     * Problema de la entrada `permission:<clave>[:ámbito]` (M-2), o `null` si cumple: la clave sigue el patrón del registro y
     * empieza por el código del módulo dueño de la ruta. LÍMITE: el segmento opcional de ámbito (`:organizacion`…) no se
     * valida aquí; lo valida el paso 1.5, que sustituye el alias provisional por el middleware real.
     */
    private static function permissionProblem(string $entry, ?string $ownerCode): ?string
    {
        $key = explode(':', $entry)[1] ?? '';

        if ($key === '') {
            return 'permission sin clave de permiso';
        }
        if (preg_match(ModuleRegistry::PERMISSION_KEY_PATTERN, $key) !== 1) {
            return 'la clave de permiso «'.$key.'» no tiene el formato módulo.recurso.acción';
        }
        if ($ownerCode !== null && ! str_starts_with($key, $ownerCode.'.')) {
            return 'el permiso «'.$key.'» no es del módulo de su ruta ('.$ownerCode.')';
        }

        return null;
    }

    /**
     * Módulo dueño de cada ruta que registran los `Http/routes.php` de los módulos (M-3): se cargan en un enrutador aparte,
     * como en {@see TestingRoutes}, y se atribuye por la firma. Un fichero que no se puede cargar es una violación.
     *
     * @param  list<ModuleSet>  $sets
     * @param  list<string>  $violations
     * @return array<string, string> firma => espacio de nombres del módulo
     */
    private static function routeFileOwners(array $sets, array &$violations): array
    {
        $owners = [];

        foreach ($sets as $set) {
            foreach ($set->modules() as $module) {
                $file = $set->root.'/'.$module.'/Http/routes.php';
                if (! is_file($file)) {
                    continue;
                }

                $original = RouteFacade::getFacadeRoot();
                $fresh = new Router(app('events'), app());
                RouteFacade::swap($fresh);
                try {
                    require $file;
                } catch (Throwable $e) {
                    $violations[] = self::relative($file).': no se puede cargar para atribuir sus rutas ('.$e->getMessage().')';
                } finally {
                    RouteFacade::swap($original);
                }

                foreach ($fresh->getRoutes()->getRoutes() as $route) {
                    $owners[self::signature($route)] = $set->namespaceOf($module);
                }
            }
        }

        return $owners;
    }

    /** @param  list<string>  $middleware */
    private static function indexOf(array $middleware, string $alias): ?int
    {
        foreach ($middleware as $index => $entry) {
            if ($entry === $alias || str_starts_with($entry, $alias.':')) {
                return $index;
            }
        }

        return null;
    }

    private static function relative(string $file): string
    {
        return str_replace([base_path().'/', sys_get_temp_dir().'/'], '', $file);
    }
}
