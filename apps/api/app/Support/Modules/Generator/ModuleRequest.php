<?php

declare(strict_types=1);

namespace App\Support\Modules\Generator;

/**
 * Petición de generación ya validada (spec 0.10 §5.1). Las rutas son absolutas y sin barra final. El directorio y el
 * espacio de nombres del módulo salen del código en PascalCase y el idioma y el prefijo de claves, del código en
 * minúsculas (DEC-129).
 */
final readonly class ModuleRequest
{
    /**
     * @param  list<string>  $dependsOn
     * @param  string  $timestamp  prefijo del nombre de la migración (`AAAA_MM_DD_HHMMSS`)
     * @param  string  $path  raíz de los módulos (`app/Modules` por defecto)
     * @param  string  $namespace  espacio de nombres de esa raíz
     * @param  string  $langPath  raíz de los ficheros de idioma (`lang` por defecto)
     * @param  string  $testsPath  raíz de los tests de módulo (`tests/Feature` por defecto)
     * @param  list<string>  $languages  directorios de idioma del registro (`config/locales.php`)
     */
    public function __construct(
        public string $code,
        public string $name,
        public int $phase,
        public array $dependsOn,
        public bool $essential,
        public ?string $entity,
        public ?string $table,
        public ?string $alias,
        public string $timestamp,
        public string $path,
        public string $namespace,
        public string $langPath,
        public string $testsPath,
        public array $languages,
        public bool $defaultLangPath,
    ) {}

    /** `ONCALL` → `Oncall` */
    public function directory(): string
    {
        return ucfirst(strtolower($this->code));
    }

    /** `ONCALL` → `oncall` */
    public function lower(): string
    {
        return strtolower($this->code);
    }

    public function moduleDirectory(): string
    {
        return $this->path.'/'.$this->directory();
    }

    public function moduleNamespace(): string
    {
        return $this->namespace.'\\'.$this->directory();
    }

    public function hasEntity(): bool
    {
        return $this->entity !== null;
    }
}
