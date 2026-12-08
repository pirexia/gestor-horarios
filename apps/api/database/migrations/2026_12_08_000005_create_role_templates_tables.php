<?php

use App\Support\Database\OrganizationSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Propietario lógico: PERM (paso 0.8, DEC-65). Plantillas globales de rol `role_templates` y `role_template_permissions`
 * (spec 0.8 §5.1; DEC-84). El 1.5 las traslada a su módulo con el mismo nombre de fichero.
 *
 * Catálogos de plataforma, sin `organization_id` ni RLS; se identifican por `system_key`, sin `public_id`. FK simples y
 * `NO ACTION` (ADR-003 §4). `horarios_app` solo `SELECT`; las escriben las migraciones de módulo como `horarios_owner`,
 * que son también quienes validan que `scope` esté en `permissions.applicable_scopes`.
 *
 * Las 8 filas son valores fijos del esquema (las claves de sistema del `CHECK`), por eso van en la migración. Los permisos
 * de cada plantilla los añade la migración de cada módulo.
 *
 * Expand puro: tablas nuevas. Reversión: `down()`.
 */
return new class extends Migration
{
    private const SYSTEM_KEYS = [
        'admin_organizacion', 'rrhh', 'admin_branch', 'gestor_equipo',
        'coordinador_guardias', 'empleado', 'auditor_dpo', 'visualizador',
    ];

    public function up(): void
    {
        Schema::create('role_templates', function (Blueprint $table) {
            $table->id();
            $table->text('system_key')->unique();
            $table->text('name_key');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
        });

        Schema::create('role_template_permissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('role_template_id')->constrained('role_templates');
            $table->foreignId('permission_id')->constrained('permissions');
            $table->text('scope');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->unique(['role_template_id', 'permission_id']);
        });

        $keys = "'".implode("', '", self::SYSTEM_KEYS)."'";
        DB::unprepared(<<<SQL
            ALTER TABLE role_templates
                ADD CONSTRAINT role_templates_system_key_check CHECK (system_key IN ({$keys}));
            ALTER TABLE role_template_permissions
                ADD CONSTRAINT role_template_permissions_scope_check CHECK (scope IN ('organizacion', 'branch', 'equipo', 'propio'));
            SQL);

        DB::table('role_templates')->insert(array_map(
            static fn (string $key): array => ['system_key' => $key, 'name_key' => "roles.system.{$key}"],
            self::SYSTEM_KEYS,
        ));

        OrganizationSchema::grant('role_templates', ['SELECT']);
        OrganizationSchema::grant('role_template_permissions', ['SELECT']);
    }

    public function down(): void
    {
        Schema::dropIfExists('role_template_permissions');
        Schema::dropIfExists('role_templates');
    }
};
