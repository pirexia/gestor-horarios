<?php

declare(strict_types=1);

namespace App\Support\Modules\Generator;

use App\Support\Modules\ModuleRegistry;
use App\Support\Time\Clock;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Valida TODO antes de que se escriba el primer fichero (spec 0.10 §5.1, DEC-132, REQ-CORE-900) y construye la petición.
 * Reúne todos los errores, traducidos (INV-009), en una {@see InvalidModuleRequest}.
 */
final class ModuleRequestFactory
{
    public const DEFAULT_PATH = 'app/Modules';

    public const DEFAULT_NAMESPACE = 'App\\Modules';

    public const DEFAULT_LANG_PATH = 'lang';

    public const DEFAULT_TESTS_PATH = 'tests/Feature';

    /** Único lugar, fuera de los valores por defecto, donde puede escribir (DEC-148 a). */
    public const FIXTURES_PATH = 'tests/Fixtures';

    public const FIXTURES_NAMESPACE = 'Tests\\Fixtures\\Modules';

    private const NAME_PATTERN = '/^[a-z][a-z0-9_]*$/D';

    private const ENTITY_PATTERN = '/^[A-Z][A-Za-z0-9]*$/D';

    public function __construct(
        private readonly ModuleInventory $inventory,
        private readonly Clock $clock,
        private readonly string $basePath,
    ) {}

    /**
     * @param  array{code: string, name: ?string, phase: mixed, depends_on: ?string, essential: bool, entity: ?string, table: ?string, alias: ?string, timestamp: ?string, path: string, namespace: string, lang_path: string, tests_path: string}  $input
     * @param  list<string>  $languages  directorios de idioma del registro
     *
     * @throws InvalidModuleRequest
     */
    public function make(array $input, array $languages): ModuleRequest
    {
        $errors = [];
        $code = $input['code'];

        if (preg_match(ModuleRegistry::CODE_PATTERN, $code) !== 1) {
            $errors[] = self::message('make_module.errors.code_format', ['code' => $code]);
        }

        $name = trim((string) $input['name']);
        if ($name === '') {
            $errors[] = self::message('make_module.errors.name_required');
        }

        $phase = $input['phase'];
        if (! is_scalar($phase) || preg_match('/^\d+$/D', (string) $phase) !== 1) {
            $errors[] = self::message('make_module.errors.phase_invalid');
        }

        [$path, $namespace, $langPath, $testsPath] = $this->destinations($input, $errors);

        $dependsOn = $this->dependencies($input, $errors);

        [$entity, $table, $alias] = $this->entity($input, $errors);

        $timestamp = $this->timestamp($input['timestamp'], $errors);

        if ($errors !== []) {
            throw new InvalidModuleRequest($errors);
        }

        $request = new ModuleRequest(
            $code, $name, (int) $phase, $dependsOn, $input['essential'], $entity, $table, $alias,
            $timestamp, $path, $namespace, $langPath, $testsPath, $languages,
            $input['lang_path'] === self::DEFAULT_LANG_PATH,
        );

        $errors = $this->existing($request);
        if ($errors !== []) {
            throw new InvalidModuleRequest($errors);
        }

        return $request;
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  list<string>  $errors
     * @return array{0: string, 1: string, 2: string, 3: string}
     */
    private function destinations(array $input, array &$errors): array
    {
        $paths = [];
        $defaults = 0;
        foreach (['path' => self::DEFAULT_PATH, 'lang_path' => self::DEFAULT_LANG_PATH, 'tests_path' => self::DEFAULT_TESTS_PATH] as $option => $default) {
            $value = (string) $input[$option];
            $absolute = $this->normalize($value);
            $paths[$option] = $absolute ?? $this->basePath.'/'.$default;

            if ($value === $default) {
                $defaults++;

                continue;
            }
            $fixtures = $this->basePath.'/'.self::FIXTURES_PATH.'/';
            if ($absolute === null || ! str_starts_with($absolute.'/', $fixtures)) {
                $errors[] = self::message('make_module.errors.destination_forbidden', ['option' => str_replace('_', '-', $option), 'value' => $value]);
            }
        }

        // Las tres rutas van juntas: todas las de por defecto o todas bajo tests/Fixtures, nunca una mezcla.
        if ($defaults > 0 && $defaults < count($paths)) {
            $errors[] = self::message('make_module.errors.destination_mixed');
        }

        // Ruta y espacio de nombres van emparejados: lo de la aplicación o lo de los *fixtures*, nunca mezclado.
        $namespace = (string) $input['namespace'];
        $pairedWithDefaults = $input['path'] === self::DEFAULT_PATH && $namespace === self::DEFAULT_NAMESPACE;
        $pairedWithFixtures = $input['path'] !== self::DEFAULT_PATH && $namespace === self::FIXTURES_NAMESPACE;
        if (! $pairedWithDefaults && ! $pairedWithFixtures) {
            $errors[] = self::message('make_module.errors.namespace_forbidden', ['value' => $namespace]);
        }

        return [$paths['path'], $namespace, $paths['lang_path'], $paths['tests_path']];
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  list<string>  $errors
     * @return list<string>
     */
    private function dependencies(array $input, array &$errors): array
    {
        $dependsOn = [];
        foreach (explode(',', (string) ($input['depends_on'] ?? '')) as $dependency) {
            $dependency = trim($dependency);
            if ($dependency !== '' && ! in_array($dependency, $dependsOn, true)) {
                $dependsOn[] = $dependency;
            }
        }

        $known = $this->inventory->modules();
        foreach ($dependsOn as $dependency) {
            if (preg_match(ModuleRegistry::CODE_PATTERN, $dependency) !== 1) {
                $errors[] = self::message('make_module.errors.dependency_format', ['code' => $dependency]);
            } elseif ($dependency === $input['code']) {
                $errors[] = self::message('make_module.errors.dependency_cycle');
            } elseif (! isset($known[$dependency])) {
                $errors[] = self::message('make_module.errors.dependency_unknown', ['code' => $dependency]);
            } elseif ($input['essential'] && ! $known[$dependency]->essential()) {
                $errors[] = self::message('make_module.errors.essential_dependency', ['code' => $dependency]);
            }
        }

        return $dependsOn;
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  list<string>  $errors
     * @return array{0: ?string, 1: ?string, 2: ?string}
     */
    private function entity(array $input, array &$errors): array
    {
        $given = array_filter([$input['entity'], $input['table'], $input['alias']], static fn (mixed $value): bool => $value !== null && $value !== '');
        if ($given === []) {
            return [null, null, null];
        }
        if (count($given) !== 3) {
            $errors[] = self::message('make_module.errors.entity_options');

            return [null, null, null];
        }

        [$entity, $table, $alias] = [(string) $input['entity'], (string) $input['table'], (string) $input['alias']];

        if (preg_match(self::ENTITY_PATTERN, $entity) !== 1) {
            $errors[] = self::message('make_module.errors.entity_format', ['entity' => $entity]);
        }
        if (preg_match(self::NAME_PATTERN, $table) !== 1) {
            $errors[] = self::message('make_module.errors.table_format', ['table' => $table]);
        }
        if (preg_match(self::NAME_PATTERN, $alias) !== 1) {
            $errors[] = self::message('make_module.errors.alias_format', ['alias' => $alias]);
        }

        return [$entity, $table, $alias];
    }

    /** @param  list<string>  $errors */
    private function timestamp(?string $given, array &$errors): string
    {
        if ($given === null || $given === '') {
            return $this->clock->now()->utc()->format('Y_m_d_His');
        }

        $parsed = DateTimeImmutable::createFromFormat('!Y_m_d_His', $given, new DateTimeZone('UTC'));
        $valid = preg_match('/^\d{4}_\d{2}_\d{2}_\d{6}$/D', $given) === 1
            && $parsed !== false
            && $parsed->format('Y_m_d_His') === $given;
        if (! $valid) {
            $errors[] = self::message('make_module.errors.timestamp_invalid', ['timestamp' => $given]);
        }

        return $given;
    }

    /**
     * Lo que ya existe: módulo, directorio, tabla y alias. Solo se consulta con la petición ya bien formada.
     *
     * @return list<string>
     */
    private function existing(ModuleRequest $request): array
    {
        $errors = [];

        if (isset($this->inventory->modules()[$request->code])) {
            $errors[] = self::message('make_module.errors.code_exists', ['code' => $request->code]);
        }
        if (file_exists($request->moduleDirectory())) {
            $errors[] = self::message('make_module.errors.directory_exists', ['path' => $this->relative($request->moduleDirectory())]);
        }

        if ($request->hasEntity()) {
            try {
                if (in_array($request->table, $this->inventory->tables(), true)) {
                    $errors[] = self::message('make_module.errors.table_exists', ['table' => (string) $request->table]);
                }
            } catch (InventoryUnavailable $e) {
                $errors[] = self::message('make_module.errors.catalog_unavailable', ['reason' => $e->getMessage()]);
            }
            if (in_array($request->alias, $this->inventory->aliases(), true)) {
                $errors[] = self::message('make_module.errors.alias_exists', ['alias' => (string) $request->alias]);
            }
        }

        return $errors;
    }

    /** Ruta absoluta normalizada (sin `.` ni `..`), o `null` si sube por encima de la raíz del proyecto. */
    private function normalize(string $path): ?string
    {
        $full = str_starts_with($path, '/') ? $path : $this->basePath.'/'.$path;
        $parts = [];
        foreach (explode('/', $full) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                if ($parts === []) {
                    return null;
                }
                array_pop($parts);

                continue;
            }
            $parts[] = $segment;
        }
        $normalized = '/'.implode('/', $parts);

        return str_starts_with($normalized.'/', $this->basePath.'/') ? $normalized : null;
    }

    /** @param  array<string, string>  $replace */
    private static function message(string $key, array $replace = []): string
    {
        return (string) __($key, $replace);
    }

    public function relative(string $path): string
    {
        return str_starts_with($path, $this->basePath.'/') ? substr($path, strlen($this->basePath) + 1) : $path;
    }
}
