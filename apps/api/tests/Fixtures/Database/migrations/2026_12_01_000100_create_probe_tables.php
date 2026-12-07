<?php

use App\Support\Database\OrganizationSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Tests\Support\ProbeGrants;

/**
 * Tablas de sonda del paso 0.7 (spec §10, REQ-CORE-020): solo existen en tests, creadas CON el ayudante de
 * migración. En el paso 0.8 la batería se reapunta a `branches` y la sonda desaparece. Datos sintéticos.
 */
return new class extends Migration
{
    public function up(): void
    {
        OrganizationSchema::create('probe_parents', 'probe_organizations', function (Blueprint $table) {
            $table->text('public_id')->unique();
            $table->text('code');
            $table->text('secret_note');   // valor centinela sintético: se busca en payloads, excepciones y respuestas
            $table->integer('visits')->default(0);   // para `increment()` de instancia
            $table->timestampTz('deleted_at')->nullable();   // papelera de ProbeSoftParent (SoftDeletes, forceDelete)
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->unique(['organization_id', 'code']);
        }, publicId: false);   // identificador propio de sonda (mayúsculas): no es el `public_id` de DEC-54
        DB::statement("alter table probe_parents add constraint probe_parents_public_id_ulid check (public_id ~ '^[0-9A-HJKMNP-TV-Z]{26}\$')");

        OrganizationSchema::create('probe_children', 'probe_organizations', function (Blueprint $table) {
            OrganizationSchema::foreign($table, 'parent_id', 'probe_parents');
            $table->text('label');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
        }, publicId: false);
        ProbeGrants::grant('probe_parents', 'probe_children');
    }

    public function down(): void
    {
        OrganizationSchema::drop('probe_children');
        OrganizationSchema::drop('probe_parents');
    }
};
