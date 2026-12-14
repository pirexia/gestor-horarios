<?php

use App\Support\Database\OrganizationSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

/**
 * Tabla `zfix_things` del módulo ZFIX. Generada por `make:module` (stubs v2, spec 0.10, DEC-134):
 * `organization_id` con RLS forzada, `public_id` ULID, disparador de organización archivada y privilegios explícitos
 * `SELECT` e `INSERT` (sin `UPDATE` ni `DELETE`: la migración del módulo concede `UPDATE` por columna cuando lo necesite).
 * Sin `deleted_at` (INV-004 lo decide la especificación del módulo).
 *
 * Guía para el módulo cuando amplíe esta tabla o cree otras:
 * - Las claves foráneas, con `OrganizationSchema::foreign()` (FK compuesta con organización e índice hijo), no con
 *   `$table->foreign()` a secas.
 * - `UPDATE` solo por columna (`GRANT UPDATE (columna)`), y nunca sobre `id`, `public_id`, `organization_id` ni `created_at`
 *   (issue #85).
 * - Índices de consulta con `organization_id` en primer lugar.
 * - Tablas de alto crecimiento: `OrganizationSchema::createPartitioned()` y particiones por adelantado con `partition()`.
 */
return new class extends Migration
{
    public function up(): void
    {
        OrganizationSchema::create('zfix_things', 'organizations', function (Blueprint $table): void {
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
        });
    }

    /**
     * Reversión aprobada del RUNBOOK (la ejecuta una persona, no un agente). `OrganizationSchema::drop()` destruye la tabla y sus datos: si el módulo
     * añade filas a esta tabla, la reversión las pierde.
     */
    public function down(): void
    {
        OrganizationSchema::drop('zfix_things');
    }
};
