<?php

declare(strict_types=1);

namespace App\Support\Modules\Generator;

use App\Support\Audit\AuditRegistry;
use App\Support\Modules\ModuleRegistry;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\Facades\Schema;
use Throwable;

/** Inventario real: registro de módulos, catálogo de la base de datos, migraciones del proyecto y registro de auditoría. */
final readonly class RegisteredModuleInventory implements ModuleInventory
{
    public function __construct(
        private ModuleRegistry $modules,
        private AuditRegistry $audit,
        private Repository $config,
        private string $basePath,
    ) {}

    public function modules(): array
    {
        return $this->modules->all();
    }

    public function tables(): array
    {
        $tables = array_keys((array) $this->config->get('organizations.shared_tables', []));

        try {
            foreach (Schema::getTables() as $table) {
                $tables[] = (string) $table['name'];
            }
        } catch (Throwable $e) {
            throw new InventoryUnavailable($e->getMessage(), 0, $e);
        }

        $migrations = [
            ...(glob($this->basePath.'/database/migrations/*.php') ?: []),
            ...(glob($this->basePath.'/app/Modules/*/Database/migrations/*.php') ?: []),
        ];
        foreach ($migrations as $file) {
            array_push($tables, ...self::tablesIn((string) file_get_contents($file)));
        }

        $tables = array_values(array_unique($tables));
        sort($tables);

        return $tables;
    }

    public function aliases(): array
    {
        $aliases = [];
        foreach (array_keys($this->audit->coverage()) as $table) {
            $alias = $this->audit->aliasForTable($table);
            if ($alias !== null) {
                $aliases[] = $alias;
            }
        }
        sort($aliases);

        return array_values(array_unique($aliases));
    }

    /** @return list<string> tablas que crea o toca una migración (el ayudante, el constructor de esquema o SQL) */
    private static function tablesIn(string $source): array
    {
        $names = [];
        if (preg_match_all('/(?:::|->)\s*(?:create|createPartitioned|table|drop|dropIfExists|partition|rename)\(\s*[\'"]([a-z_][a-z0-9_]*)[\'"]/', $source, $matches) > 0) {
            array_push($names, ...$matches[1]);
        }
        if (preg_match_all('/create\s+table\s+(?:if\s+not\s+exists\s+)?([a-z_][a-z0-9_]*)/i', $source, $sql) > 0) {
            array_push($names, ...array_map('strtolower', $sql[1]));
        }

        return $names;
    }
}
