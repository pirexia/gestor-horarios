<?php

use App\Support\Database\OrganizationSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;

/**
 * Propietario lógico: CORE (paso 0.8, DEC-65). Tabla `audit_logs` (spec 0.8 §5.1; DEC-51, 63, 80 y 81; ADR-003 §12;
 * REQ-CORE-077 a 079). El 1.1 la traslada a su módulo con el mismo nombre de fichero. Quién escribe y qué, el 0.9.
 *
 * - Solo anexar: `horarios_app` tiene `SELECT` e `INSERT` (y uso de la secuencia), en el padre y en cada partición;
 *   `horarios_platform` y `horarios_resolver`, nada. Sin `updated_at` ni `public_id`.
 * - Particionada por rango de `occurred_at` (lo fija la aplicación con el reloj inyectado: sin `DEFAULT`). Sin partición
 *   `DEFAULT`: las particiones anuales las crean las migraciones siguientes, UNA por año (DEC-80).
 * - Sin FK al actor ni al objeto (DEC-63): el rastro sobrevive a la anonimización. Nada referencia esta tabla.
 * - Los índices se crean en el padre ANTES de las particiones: cada una los hereda.
 *
 * Expand puro: tabla nueva. Reversión: `down()` (arrastra las particiones que queden; se niega si alguna tiene datos almacenados).
 */
return new class extends Migration
{
    public function up(): void
    {
        OrganizationSchema::createPartitioned('audit_logs', 'organizations', 'occurred_at', function (Blueprint $table) {
            $table->timestampTz('occurred_at');
            $table->text('actor_type');
            $table->bigInteger('actor_user_id')->nullable();
            $table->text('event');
            $table->text('auditable_type');
            $table->bigInteger('auditable_id')->nullable();
            $table->jsonb('changes')->nullable();
            $table->jsonb('context')->nullable();
            $table->text('request_id')->nullable();
            $table->timestampTz('created_at')->useCurrent();

            // Filtros de la consulta del 1.1 (DEC-81): rango, actor y entidad auditada. Nombres cortos explícitos (63 bytes).
            $table->index(['organization_id', 'occurred_at'], 'audit_logs_org_occurred_index');
            $table->index(['organization_id', 'actor_user_id', 'occurred_at'], 'audit_logs_org_actor_index');
            $table->index(['organization_id', 'auditable_type', 'auditable_id', 'occurred_at'], 'audit_logs_org_auditable_index');
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE audit_logs
                ADD CONSTRAINT audit_logs_actor_type_check CHECK (actor_type IN ('usuario', 'sistema')),
                ADD CONSTRAINT audit_logs_actor_user_check CHECK ((actor_type = 'usuario') = (actor_user_id IS NOT NULL));
            SQL);
    }

    public function down(): void
    {
        OrganizationSchema::dropIfWithoutStorage('audit_logs');
    }
};
