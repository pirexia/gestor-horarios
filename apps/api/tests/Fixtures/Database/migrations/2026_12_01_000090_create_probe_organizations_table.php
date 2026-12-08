<?php

use App\Support\Database\OrganizationSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Tests\Support\ProbeGrants;

/**
 * Raíz de organizaciones de SONDA (DEC-23, REQ-CORE-020): solo existe en tests. Con `public_id` ULID y la política de
 * la raíz (`id = contexto`). Se conserva tras el 0.8 para probar el mecanismo (DEC-74). NO es la tabla real `organizations`.
 */
return new class extends Migration
{
    public function up(): void
    {
        OrganizationSchema::createRoot('probe_organizations', function (Blueprint $table) {
            $table->text('public_id')->unique();
            $table->text('name');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
        }, publicId: false);
        DB::statement("alter table probe_organizations add constraint probe_organizations_public_id_ulid check (public_id ~ '^[0-9A-HJKMNP-TV-Z]{26}\$')");
        ProbeGrants::grant('probe_organizations');
    }

    public function down(): void
    {
        OrganizationSchema::drop('probe_organizations');
    }
};
