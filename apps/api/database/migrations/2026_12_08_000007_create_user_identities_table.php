<?php

use App\Support\Database\OrganizationSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;

/**
 * Propietario lógico: AUTH (paso 0.8, DEC-65). Tabla `user_identities` (spec 0.8 §5.1; REQ-AUTH-004 a 006, REQ-CORE-072).
 * El 1.2 la traslada a su módulo con el mismo nombre de fichero.
 *
 * - Una identidad por proveedor y usuario; esa unicidad hace además de índice hijo de la FK compuesta a `users`.
 * - `(entra_tenant_id, entra_object_id)` único en TODA la plataforma (DEC-68), de la lista cerrada de REQ-CORE-083.
 *   Las identidades `local` llevan ambos a `NULL`, que no colisionan.
 * - Lista de columnas CERRADA: sin material de credenciales (DEC-56).
 * - Con `DELETE` (desvincular es borrar; lo audita el 0.9). `UPDATE` solo de `linked_at` y `updated_at`: el vínculo
 *   (`user_id`, `provider`, `entra_tenant_id`, `entra_object_id`) es inmutable, porque reapuntarlo equivale a tomar la
 *   cuenta (DEC-91).
 *
 * Expand puro: tabla nueva. Reversión: `down()`.
 */
return new class extends Migration
{
    public function up(): void
    {
        OrganizationSchema::create('user_identities', 'organizations', function (Blueprint $table) {
            OrganizationSchema::foreign($table, 'user_id', 'users', withIndex: false);
            $table->text('provider');
            $table->uuid('entra_tenant_id')->nullable();
            $table->uuid('entra_object_id')->nullable();
            $table->timestampTz('linked_at');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->unique(['organization_id', 'user_id', 'provider']);
            $table->unique(['entra_tenant_id', 'entra_object_id']);
        }, ['SELECT', 'INSERT', 'DELETE']);

        DB::unprepared(<<<'SQL'
            ALTER TABLE user_identities
                ADD CONSTRAINT user_identities_provider_check CHECK (provider IN ('local', 'entra')),
                ADD CONSTRAINT user_identities_provider_coherence CHECK (
                    (provider = 'local' AND entra_tenant_id IS NULL AND entra_object_id IS NULL)
                    OR (provider = 'entra' AND entra_tenant_id IS NOT NULL AND entra_object_id IS NOT NULL)
                );

            GRANT UPDATE (linked_at, updated_at) ON user_identities TO horarios_app;
            SQL);
    }

    public function down(): void
    {
        OrganizationSchema::drop('user_identities');
    }
};
