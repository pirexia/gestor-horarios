<?php

use App\Support\Database\OrganizationSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Propietario lógico: CORE (paso 0.8, DEC-65). Catálogo compartido `modules` (spec 0.8 §5.1; DEC-55; REQ-CORE-075).
 * El 1.1 la traslada a su módulo con el mismo nombre de fichero.
 *
 * Sin `organization_id` ni RLS (registro `shared_tables`, categoría `catalogo`); se identifica por `code`, sin `public_id`.
 * `horarios_app` solo `SELECT`. La migración no inserta filas: la sincronización desde los descriptores queda fuera del 0.8.
 *
 * Expand puro: tabla nueva. Reversión: `down()`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('modules', function (Blueprint $table) {
            $table->id();
            $table->text('code')->unique();
            $table->text('name_key');
            $table->smallInteger('phase');
            $table->boolean('essential');
            $table->addColumn('raw', 'depends_on', ['definition' => "text[] not null default '{}'"]);
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
        });

        DB::statement("ALTER TABLE modules ADD CONSTRAINT modules_code_format CHECK (code ~ '^[A-Z]{2,8}$')");
        OrganizationSchema::grant('modules', ['SELECT']);
    }

    public function down(): void
    {
        Schema::dropIfExists('modules');
    }
};
