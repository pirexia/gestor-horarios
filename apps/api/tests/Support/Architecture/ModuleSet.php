<?php

declare(strict_types=1);

namespace Tests\Support\Architecture;

/**
 * Una raíz de módulos para las reglas de arquitectura del paso 0.10 (DEC-148 (e)): directorio, espacio de nombres, dónde
 * están sus ficheros de idioma y sus tests, y los módulos que quedan fuera de la regla de estructura (DEC-138).
 */
final readonly class ModuleSet
{
    /** Módulos de *fixture* que prueban mecanismos y no siguen la estructura (DEC-138; hecho 3 de la spec). `Ajeno` es el proveedor falso de `ModuleLoaderTest`. */
    public const STRUCTURE_EXEMPT = ['Demo', 'Auditoria', 'Ajeno'];

    /** @param  list<string>  $structureExempt directorios de módulo fuera de la regla de estructura */
    public function __construct(
        public string $root,
        public string $namespace,
        public string $langPath,
        public string $testsPath,
        public array $structureExempt = [],
    ) {}

    /** `app/Modules`: los módulos reales. */
    public static function application(): self
    {
        return new self(base_path('app/Modules'), 'App\\Modules', base_path('lang'), base_path('tests/Feature'));
    }

    /** `tests/Fixtures/Modules`: los módulos de *fixture* (Demo y Auditoria, hoy). */
    public static function fixtures(): self
    {
        return new self(
            base_path('tests/Fixtures/Modules'),
            'Tests\\Fixtures\\Modules',
            base_path('tests/Fixtures/lang'),
            base_path('tests/Feature'),
            self::STRUCTURE_EXEMPT,
        );
    }

    /** @return list<self> las raíces reales del proyecto */
    public static function project(): array
    {
        return [self::application(), self::fixtures()];
    }

    /** @return list<string> directorios de módulo (nombres) */
    public function modules(): array
    {
        $dirs = array_map('basename', glob(rtrim($this->root, '/').'/*', GLOB_ONLYDIR) ?: []);
        sort($dirs);

        return $dirs;
    }

    public function namespaceOf(string $module): string
    {
        return $this->namespace.'\\'.$module;
    }
}
