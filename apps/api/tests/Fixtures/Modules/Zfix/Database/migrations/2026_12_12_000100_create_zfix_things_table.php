<?php

use App\Support\Database\OrganizationSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

/**
 * Tabla `zfix_things` del módulo ZFIX. Generada por `make:module` (stubs v1, spec 0.10, DEC-134):
 * `organization_id` con RLS forzada, `public_id` ULID, disparador de organización archivada y privilegios explícitos
 * `SELECT` e `INSERT` (sin `UPDATE` ni `DELETE`: la migración del módulo concede `UPDATE` por columna cuando lo necesite).
 * Sin `deleted_at` (INV-004 lo decide la especificación del módulo).
 */
return new class extends Migration
{
    public function up(): void
    {
        OrganizationSchema::create('zfix_things', 'organizations', function (Blueprint $table): void {
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        OrganizationSchema::drop('zfix_things');
    }
};
