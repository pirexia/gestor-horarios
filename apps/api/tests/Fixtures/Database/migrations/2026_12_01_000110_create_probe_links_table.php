<?php

use App\Support\Database\OrganizationSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Tests\Support\ProbeGrants;

/**
 * Tabla pivote de sonda (REQ-CORE-002, REQ-CORE-003): enlaza dos filas de `probe_parents` y se usa SIN modelo
 * (`belongsToMany` attach/detach/sync), que no pasa por el constructor de organización: lo frenan la FK compuesta y la RLS.
 * Solo existe en tests (REQ-CORE-020). Datos sintéticos.
 */
return new class extends Migration
{
    public function up(): void
    {
        OrganizationSchema::create('probe_parent_links', 'probe_organizations', function (Blueprint $table) {
            OrganizationSchema::foreign($table, 'parent_id', 'probe_parents');
            OrganizationSchema::foreign($table, 'linked_id', 'probe_parents');
            $table->unique(['organization_id', 'parent_id', 'linked_id']);
        }, publicId: false);
        ProbeGrants::grant('probe_parent_links');
    }

    public function down(): void
    {
        OrganizationSchema::drop('probe_parent_links');
    }
};
