<?php

use App\Support\Database\OrganizationSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;

/**
 * Propietario lógico: CORE (paso 0.8, DEC-65). Tabla `module_subscriptions` (spec 0.8 §5.1; DEC-70 y 76; REQ-CORE-076).
 * El 1.1 la traslada a su módulo con el mismo nombre de fichero.
 *
 * - Dos niveles (DEC-70): la fila presente significa «disponible» y la crea la plataforma; `enabled` lo cambia la
 *   organización. Sin `public_id`: se identifica por el código del módulo.
 * - `horarios_app`: `SELECT` y `UPDATE (enabled, enabled_changed_at, updated_at)`; sin `INSERT` ni `DELETE`.
 * - `horarios_platform` (DEC-76): `INSERT` y `USAGE` de la secuencia de `id`, nada más. Sin contexto, el alta indica
 *   `organization_id` explícito y no usa `RETURNING` ni `ON CONFLICT` (exigirían `SELECT`).
 * - La unicidad `(organization_id, module_id)` hace de índice; la FK a `modules` es simple (catálogo).
 *
 * Expand puro: tabla nueva. Reversión: `down()`.
 */
return new class extends Migration
{
    public function up(): void
    {
        OrganizationSchema::create('module_subscriptions', 'organizations', function (Blueprint $table) {
            $table->foreignId('module_id')->constrained('modules');
            $table->boolean('enabled')->default(false);
            $table->timestampTz('enabled_changed_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->unique(['organization_id', 'module_id']);
        }, ['SELECT']);

        DB::unprepared(<<<'SQL'
            GRANT UPDATE (enabled, enabled_changed_at, updated_at) ON module_subscriptions TO horarios_app;
            GRANT INSERT ON module_subscriptions TO horarios_platform;
            GRANT USAGE ON SEQUENCE module_subscriptions_id_seq TO horarios_platform;
            SQL);
    }

    public function down(): void
    {
        OrganizationSchema::drop('module_subscriptions');
    }
};
