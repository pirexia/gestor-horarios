<?php

use App\Support\Database\OrganizationSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;

/**
 * Propietario lógico: AUTH (paso 0.8, DEC-65). Tabla `users` (spec 0.8 §5.1 y §5.4; REQ-AUTH-001 a 003, REQ-CORE-072).
 * El 1.2 la traslada a su módulo con el mismo nombre de fichero.
 *
 * - Un usuario por persona de la misma organización (DEC-58): FK compuesta y `UNIQUE (organization_id, person_id)`,
 *   que hace además de índice hijo de la FK.
 * - `email_normalized` único en TODA la plataforma y sobre todas las filas, también desactivadas (D-49, DEC-66): es una
 *   de las dos unicidades sin `organization_id` de la lista cerrada (REQ-CORE-083). La normalización la hace
 *   `App\Support\Email\EmailNormalizer`; el `CHECK` solo comprueba la forma.
 * - Lista de columnas CERRADA (REQ-CORE-072): sin material de credenciales (DEC-56).
 * - Sin `DELETE`. `UPDATE` por columna: nunca `id`, `public_id`, `organization_id`, `created_at` ni `person_id` (el
 *   vínculo con la persona es inmutable, DEC-91).
 *
 * Expand puro: tabla nueva. Reversión: `down()`.
 */
return new class extends Migration
{
    public function up(): void
    {
        OrganizationSchema::create('users', 'organizations', function (Blueprint $table) {
            OrganizationSchema::foreign($table, 'person_id', 'people', withIndex: false);
            $table->text('email');
            $table->text('email_normalized')->unique();
            $table->text('status')->default('activo');
            $table->text('locale')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->unique(['organization_id', 'person_id']);
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE users
                ADD CONSTRAINT users_status_check CHECK (status IN ('activo', 'desactivado')),
                ADD CONSTRAINT users_email_normalized_form CHECK (
                    email_normalized = lower(email_normalized)
                    AND email_normalized !~ '^\s|\s$'
                    AND strpos(email_normalized, '@') > 0
                    AND email_normalized IS NFC NORMALIZED
                );

            GRANT UPDATE (email, email_normalized, status, locale, updated_at) ON users TO horarios_app;
            SQL);
    }

    public function down(): void
    {
        OrganizationSchema::drop('users');
    }
};
