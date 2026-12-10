<?php

declare(strict_types=1);

namespace App\Support\Audit;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use InvalidArgumentException;

/**
 * Fuente única de la auditoría (spec 0.9 DEC-94, DEC-95, DEC-97 y DEC-118; ADR-004 §1): alias por tabla, eventos con las
 * claves admitidas de `context` y mapa de cobertura. La alimentan `config/audit.php` (núcleo) y, desde el 1.1, el
 * proveedor de cada módulo.
 *
 * El *morph map* estricto se deriva de aquí: `auditable_type` guarda el alias, nunca el nombre de clase, y una tabla sin
 * modelo tiene alias igualmente.
 */
final class AuditRegistry
{
    public const ALIAS_PATTERN = '/^[a-z][a-z0-9_]*$/D';

    public const EVENT_PATTERN = '/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)*$/D';

    /** Tipos de valor admitidos en `context` (DEC-97). Nunca texto libre. */
    public const CONTEXT_TYPES = ['code', 'int', 'bool', 'ulid'];

    /** @var array<string, array{alias: string, model: class-string<Model>|null}> por tabla */
    private array $types = [];

    /** @var array<string, array<string, string>> código de evento => [clave de context => tipo] */
    private array $events = [];

    /** @var array<string, array<string, string>> código de evento de PLATAFORMA => [clave de context => tipo] */
    private array $platformEvents = [];

    /** @var array<string, array<string, mixed>> por tabla */
    private array $coverage = [];

    /** @var array<string, true> finalidades de lectura sensible */
    private array $purposes = [];

    /**
     * @param  array{types?: array<string, string>, events?: array<string, array<string, string>>, platform_events?: array<string, array<string, string>>, coverage?: array<string, array<string, mixed>>, purposes?: list<string>}  $config
     */
    public function __construct(array $config = [])
    {
        foreach ($config['types'] ?? [] as $table => $alias) {
            $this->registerType($table, $alias);
        }
        foreach ($config['events'] ?? [] as $code => $keys) {
            $this->registerEvent($code, $keys);
        }
        foreach ($config['platform_events'] ?? [] as $code => $keys) {
            $this->registerPlatformEvent($code, $keys);
        }
        foreach ($config['coverage'] ?? [] as $table => $entry) {
            $this->registerCoverage($table, $entry);
        }
        foreach ($config['purposes'] ?? [] as $purpose) {
            $this->registerPurpose($purpose);
        }
    }

    /** Finalidad de una lectura sensible (spec 0.9 §5.4.1): registro cerrado, la declara el endpoint. */
    public function registerPurpose(string $purpose): void
    {
        if (! AuditChanges::isCode($purpose)) {
            throw new InvalidArgumentException("Finalidad de lectura no válida: «{$purpose}».");
        }

        $this->purposes[$purpose] = true;
    }

    public function hasPurpose(string $purpose): bool
    {
        return isset($this->purposes[$purpose]);
    }

    /** @param  class-string<Model>|null  $model */
    public function registerType(string $table, string $alias, ?string $model = null): void
    {
        if (preg_match(self::ALIAS_PATTERN, $alias) !== 1) {
            throw new InvalidArgumentException("Alias de auditoría no válido para «{$table}»: «{$alias}».");
        }
        foreach ($this->types as $other => $type) {
            if ($other !== $table && $type['alias'] === $alias) {
                throw new InvalidArgumentException("Alias de auditoría repetido: «{$alias}» («{$other}» y «{$table}»).");
            }
        }
        $previous = $this->types[$table] ?? null;
        if ($previous !== null && $previous['alias'] !== $alias) {
            throw new InvalidArgumentException("La tabla «{$table}» ya tiene el alias «{$previous['alias']}»: no cambia.");
        }

        $this->types[$table] = ['alias' => $alias, 'model' => $model ?? $previous['model'] ?? null];
        $this->enforceMorphMap();
    }

    /** @param  array<string, string>  $contextKeys  clave => tipo de {@see self::CONTEXT_TYPES} */
    public function registerEvent(string $code, array $contextKeys = []): void
    {
        if (preg_match(self::EVENT_PATTERN, $code) !== 1) {
            throw new InvalidArgumentException("Código de evento no válido: «{$code}».");
        }
        if (array_diff($contextKeys, self::CONTEXT_TYPES) !== [] || isset($contextKeys['origin']) || isset($contextKeys['command'])) {
            throw new InvalidArgumentException("Claves de context no válidas para el evento «{$code}».");
        }

        $this->events[$code] = $contextKeys;
    }

    /**
     * Evento del rastro de plataforma (`platform_audit_logs`, DEC-115): registro aparte del de organización, con la misma
     * forma y las mismas reglas.
     *
     * @param  array<string, string>  $contextKeys  clave => tipo de {@see self::CONTEXT_TYPES}
     */
    public function registerPlatformEvent(string $code, array $contextKeys = []): void
    {
        if (preg_match(self::EVENT_PATTERN, $code) !== 1) {
            throw new InvalidArgumentException("Código de evento de plataforma no válido: «{$code}».");
        }
        if (array_diff($contextKeys, self::CONTEXT_TYPES) !== [] || isset($contextKeys['origin']) || isset($contextKeys['command'])) {
            throw new InvalidArgumentException("Claves de context no válidas para el evento de plataforma «{$code}».");
        }

        $this->platformEvents[$code] = $contextKeys;
    }

    /** @return array<string, string>|null claves de `context` del evento de plataforma, o `null` si no está registrado */
    public function platformContextKeys(string $event): ?array
    {
        return $this->platformEvents[$event] ?? null;
    }

    /** @param  array<string, mixed>  $entry  ver `config/audit.php` */
    public function registerCoverage(string $table, array $entry): void
    {
        $this->coverage[$table] = $entry;
    }

    /** Alias de un modelo registrado. @throws InvalidAuditData si su clase no está registrada para su tabla */
    public function aliasFor(Model $model): string
    {
        $type = $this->types[$model->getTable()] ?? null;
        if ($type === null || $type['model'] !== $model::class) {
            throw new InvalidAuditData('El modelo '.$model::class.' no tiene alias en el registro de auditoría.');
        }

        return $type['alias'];
    }

    public function aliasForTable(string $table): ?string
    {
        return $this->types[$table]['alias'] ?? null;
    }

    /** @return array<string, string>|null claves de `context` del evento, o `null` si el código no está registrado */
    public function contextKeys(string $event): ?array
    {
        return $this->events[$event] ?? null;
    }

    /** @return array<string, class-string<Model>> alias => clase */
    public function morphMap(): array
    {
        $map = [];
        foreach ($this->types as $type) {
            if ($type['model'] !== null) {
                $map[$type['alias']] = $type['model'];
            }
        }

        return $map;
    }

    /** @return array<string, array<string, mixed>> */
    public function coverage(): array
    {
        return $this->coverage;
    }

    public function enforceMorphMap(): void
    {
        Relation::enforceMorphMap($this->morphMap());
    }
}
