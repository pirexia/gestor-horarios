<?php

use App\Support\Database\OrganizationSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Propietario lógico: PERM (paso 0.8, DEC-65). Catálogo compartido `permissions` (spec 0.8 §5.1; DEC-55 y DEC-64;
 * REQ-PERM-001). El 1.5 la traslada a su módulo con el mismo nombre de fichero.
 *
 * Sin `organization_id` ni RLS (categoría `catalogo`); se identifica por `key` (`modulo.recurso.accion`), sin `public_id`.
 * FK simple a `modules`, `NO ACTION` (ADR-003 §4): un módulo referenciado no se borra. `horarios_app` solo `SELECT`.
 *
 * Expand puro: tabla nueva. Reversión: `down()`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('permissions', function (Blueprint $table) {
            $table->id();
            $table->text('key')->unique();
            $table->foreignId('module_id')->constrained('modules');
            $table->addColumn('raw', 'applicable_scopes', ['definition' => 'text[] not null']);
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE permissions
                ADD CONSTRAINT permissions_key_format CHECK (key ~ '^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$'),
                ADD CONSTRAINT permissions_applicable_scopes_check CHECK (
                    cardinality(applicable_scopes) >= 1
                    AND array_ndims(applicable_scopes) = 1
                    AND applicable_scopes <@ ARRAY['organizacion', 'branch', 'equipo', 'propio']
                    -- Sin repetidos (un CHECK no admite subconsultas): hay tantos elementos como ámbitos distintos presentes.
                    AND cardinality(applicable_scopes) =
                        ('organizacion' = ANY (applicable_scopes))::int + ('branch' = ANY (applicable_scopes))::int
                        + ('equipo' = ANY (applicable_scopes))::int + ('propio' = ANY (applicable_scopes))::int
                );
            SQL);
        OrganizationSchema::grant('permissions', ['SELECT']);
    }

    public function down(): void
    {
        Schema::dropIfExists('permissions');
    }
};
