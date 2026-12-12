<?php

declare(strict_types=1);

namespace App\Support\Modules\Generator;

/**
 * Genera, sin escribir, los ficheros de un módulo (spec 0.10 §5.2, DEC-129 a 141). Salida determinista: depende solo de la
 * petición. Una capa no se crea hasta que tiene contenido: sin entidad no hay `Domain/` ni `Database/`.
 */
final class ModuleGenerator
{
    /** @return list<GeneratedFile> */
    public function files(ModuleRequest $request): array
    {
        $variables = $this->variables($request);
        $flags = ['entity' => $request->hasEntity(), 'essential' => $request->essential, 'custom_lang' => ! $request->defaultLangPath];
        $module = $request->moduleDirectory();
        $dir = $request->directory();

        $files = [
            new GeneratedFile($module.'/Infrastructure/'.$dir.'ServiceProvider.php', StubRenderer::render('provider', $variables + ['imports' => $this->providerImports($request)], $flags)),
            new GeneratedFile($module.'/Infrastructure/'.$dir.'Descriptor.php', StubRenderer::render('descriptor', $variables, $flags)),
            new GeneratedFile($module.'/Http/routes.php', StubRenderer::render('routes', $variables, $flags)),
        ];

        foreach ($request->languages as $language) {
            $files[] = new GeneratedFile($request->langPath.'/'.$language.'/'.$request->lower().'.php', StubRenderer::render('lang', $variables, $flags));
        }

        $files[] = new GeneratedFile($request->testsPath.'/'.$dir.'/'.$dir.'ModuleTest.php', StubRenderer::render('module-test', $variables + ['imports' => $this->moduleTestImports($request)], $flags));

        if ($request->hasEntity()) {
            $files[] = new GeneratedFile($module.'/Database/migrations/'.$request->timestamp.'_create_'.$request->table.'_table.php', StubRenderer::render('migration', $variables, $flags));
            $files[] = new GeneratedFile($module.'/Domain/Models/'.$request->entity.'.php', StubRenderer::render('model', $variables, $flags));
            $files[] = new GeneratedFile($request->testsPath.'/'.$dir.'/'.$request->entity.'IsolationTest.php', StubRenderer::render('isolation-test', $variables + ['imports' => $this->isolationTestImports($request)], $flags));
        }

        return $files;
    }

    /** @return string bloque de `use` del proveedor, en el orden alfabético que exige Pint */
    private function providerImports(ModuleRequest $request): string
    {
        $imports = [
            'App\\Support\\Modules\\DescribesModule',
            'App\\Support\\Modules\\ModuleDescriptor',
            'App\\Support\\Modules\\ModuleRegistry',
            'Illuminate\\Support\\ServiceProvider',
        ];
        if ($request->hasEntity()) {
            $imports[] = 'App\\Support\\Audit\\AuditRegistry';
            $imports[] = $request->moduleNamespace().'\\Domain\\Models\\'.$request->entity;
        }
        if (! $request->defaultLangPath) {
            $imports[] = 'Illuminate\\Translation\\FileLoader';
        }

        return self::imports($imports);
    }

    private function moduleTestImports(ModuleRequest $request): string
    {
        return self::imports([
            'App\\Support\\Modules\\ModuleLoader',
            'App\\Support\\Modules\\ModuleRegistry',
            $request->moduleNamespace().'\\Infrastructure\\'.$request->directory().'ServiceProvider',
        ]);
    }

    private function isolationTestImports(ModuleRequest $request): string
    {
        return self::imports([
            'App\\Support\\Http\\PublicIdResolver',
            'App\\Support\\Http\\ResourceNotFound',
            'App\\Support\\Organization\\OrganizationContextMissing',
            'Illuminate\\Support\\Facades\\DB',
            $request->moduleNamespace().'\\Domain\\Models\\'.$request->entity,
            'Tests\\Support\\AuditData',
            'Tests\\Support\\OrganizationData',
        ]);
    }

    /** @param  list<string>  $classes */
    private static function imports(array $classes): string
    {
        usort($classes, strcasecmp(...));

        return implode("\n", array_map(static fn (string $class): string => 'use '.$class.';', $classes));
    }

    /** @return array<string, string> */
    private function variables(ModuleRequest $request): array
    {
        return [
            'namespace' => $request->namespace,
            'namespace_php' => str_replace('\\', '\\\\', $request->namespace),
            'module' => $request->directory(),
            'code' => $request->code,
            'lower' => $request->lower(),
            'name_literal' => var_export($request->name, true),
            'phase' => (string) $request->phase,
            'depends_on_literal' => '['.implode(', ', array_map(static fn (string $code): string => var_export($code, true), $request->dependsOn)).']',
            'essential_literal' => $request->essential ? 'true' : 'false',
            'module_middleware' => $request->essential ? '' : ", 'module-enabled:".$request->code."'",
            'entity' => (string) $request->entity,
            'table' => (string) $request->table,
            'alias' => (string) $request->alias,
            'lang_loader_path' => $this->langExpression($request, '__DIR__', 1),
            'lang_test_root' => $this->langExpression($request, $request->lower().'ProviderFile()', 0),
        ];
    }

    /**
     * Expresión PHP del directorio de idioma, relativa al módulo (no depende de dónde está el proyecto, para que el
     * *fixture* dorado se regenere idéntico en otro directorio). Para `__DIR__` (en `Infrastructure/`) la raíz de módulos
     * queda a 2 niveles; para el fichero del proveedor, a 3.
     */
    private function langExpression(ModuleRequest $request, string $anchor, int $isDir): string
    {
        if ($request->defaultLangPath) {
            return 'lang_path()';
        }

        $rootParts = explode('/', trim($request->path, '/'));
        $langParts = explode('/', trim($request->langPath, '/'));
        $common = 0;
        while (isset($rootParts[$common], $langParts[$common]) && $rootParts[$common] === $langParts[$common]) {
            $common++;
        }
        $up = count($rootParts) - $common;
        $rest = implode('/', array_slice($langParts, $common));

        // `dirname(__DIR__, n)` sube desde `Infrastructure/`; `dirname($archivo, n)` desde el fichero del proveedor.
        $levels = ($isDir === 1 ? 2 : 3) + $up;

        return "dirname({$anchor}, {$levels}).'/{$rest}'";
    }
}
