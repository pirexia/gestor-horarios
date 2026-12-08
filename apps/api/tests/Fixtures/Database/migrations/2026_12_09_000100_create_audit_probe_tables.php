<?php

use App\Support\Database\OrganizationSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;

/**
 * Tablas de los *fixtures* auditables del paso 0.9 (spec §2.11, DEC-103): solo existen en tests. Cuelgan de la raíz REAL
 * `organizations` porque `audit_logs` la referencia, así que llevan también el disparador de organización archivada.
 * Datos sintéticos.
 */
return new class extends Migration
{
    public function up(): void
    {
        OrganizationSchema::create('audit_probe_items', 'organizations', function (Blueprint $table) {
            $table->text('name');                       // valor
            $table->text('note')->nullable();           // oculto
            $table->text('api_token')->nullable();      // declarado valor: lo redacta el patrón
            $table->integer('quantity')->default(0);    // valor, para increment()
            $table->text('status')->default('draft');   // valor, con DEFAULT de la base de datos
            $table->text('sensitive_note')->nullable(); // oculto y sensible: lectura auditada (REQ-CORE-091)
            $table->timestampTz('deleted_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
        }, ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);

        // Sin borrado lógico: borrado físico, y `$touches` hacia el elemento.
        OrganizationSchema::create('audit_probe_lines', 'organizations', function (Blueprint $table) {
            OrganizationSchema::foreign($table, 'item_id', 'audit_probe_items');
            $table->text('label');
            $table->text('note')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
        }, ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);
    }

    public function down(): void
    {
        DB::statement('drop table if exists audit_probe_lines');
        DB::statement('drop table if exists audit_probe_items');
    }
};
