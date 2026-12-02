<?php

use App\Support\Database\OrganizationSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

/**
 * Raíz de organizaciones de SONDA (DEC-23, REQ-CORE-020): solo existe en tests. Con `public_id` ULID y la política de
 * la raíz (`id = contexto`). El 0.8 la sustituye por la tabla real `organizations`. NO es la tabla real.
 */
return new class extends Migration
{
    public function up(): void
    {
        OrganizationSchema::createRoot('probe_organizations', function (Blueprint $table) {
            $table->char('public_id', 26)->unique();
            $table->text('name');
            $table->timestampTz('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        OrganizationSchema::drop('probe_organizations');
    }
};
