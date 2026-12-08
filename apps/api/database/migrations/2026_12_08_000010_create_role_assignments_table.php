<?php

use App\Support\Database\OrganizationSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;

/**
 * Propietario lógico: PERM (paso 0.8, DEC-65). Tabla `role_assignments` (spec 0.8 §5.1; DEC-50, 64 y 71; REQ-PERM-004 a
 * 006). El 1.5 la traslada a su módulo con el mismo nombre de fichero.
 *
 * - La asignación aporta el ancla: organización o branch. El ancla `equipo` la añade el 1.9 (DEC-71, expand).
 * - FK compuestas a `users`, `roles` y `branches` (esta anulable); la unicidad hace de índice hijo de la de `users`.
 * - `NULLS NOT DISTINCT`: una asignación de organización (sin `branch_id`) tampoco se repite.
 * - Sin `UPDATE`: una asignación se revoca (`DELETE`) y se crea otra.
 *
 * Expand puro: tabla nueva. Reversión: `down()`.
 */
return new class extends Migration
{
    public function up(): void
    {
        OrganizationSchema::create('role_assignments', 'organizations', function (Blueprint $table) {
            OrganizationSchema::foreign($table, 'user_id', 'users', withIndex: false);
            OrganizationSchema::foreign($table, 'role_id', 'roles');
            $table->text('anchor_type');
            OrganizationSchema::foreign($table, 'branch_id', 'branches', nullable: true);
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
        }, ['SELECT', 'INSERT', 'DELETE']);

        DB::unprepared(<<<'SQL'
            ALTER TABLE role_assignments
                ADD CONSTRAINT role_assignments_anchor_type_check CHECK (anchor_type IN ('organizacion', 'branch')),
                ADD CONSTRAINT role_assignments_anchor_branch_check CHECK ((anchor_type = 'branch') = (branch_id IS NOT NULL)),
                ADD CONSTRAINT role_assignments_assignment_unique
                    UNIQUE NULLS NOT DISTINCT (organization_id, user_id, role_id, anchor_type, branch_id);
            SQL);
    }

    public function down(): void
    {
        OrganizationSchema::drop('role_assignments');
    }
};
