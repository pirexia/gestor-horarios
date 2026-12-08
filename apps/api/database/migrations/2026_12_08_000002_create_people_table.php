<?php

use App\Support\Database\OrganizationSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;

/**
 * Propietario lógico: CORE (paso 0.8, DEC-65). Tabla `people` (spec 0.8 §5.1; REQ-CORE-071 y 072).
 * El 1.1 la traslada a su módulo con el mismo nombre de fichero.
 *
 * Lista de columnas CERRADA (REQ-CORE-072, INV-008): nada de salud, domicilio, documento de identidad, fecha de
 * nacimiento ni geolocalización; una columna nueva exige aprobación. Borrado lógico (DEC-57): `horarios_app` no tiene
 * `DELETE`. `UPDATE` por columna: nunca `id`, `public_id`, `organization_id` ni `created_at`.
 *
 * Expand puro: tabla nueva. Reversión: `down()`.
 */
return new class extends Migration
{
    public function up(): void
    {
        OrganizationSchema::create('people', 'organizations', function (Blueprint $table) {
            $table->text('given_name');
            $table->text('family_name')->nullable();
            $table->timestampTz('deleted_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
        }, ['SELECT', 'INSERT']);

        DB::statement('GRANT UPDATE (given_name, family_name, deleted_at, updated_at) ON people TO horarios_app');
    }

    public function down(): void
    {
        OrganizationSchema::drop('people');
    }
};
