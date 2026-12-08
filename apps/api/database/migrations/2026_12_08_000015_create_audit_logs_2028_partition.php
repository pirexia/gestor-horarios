<?php

use App\Support\Database\OrganizationSchema;
use Illuminate\Database\Migrations\Migration;

/**
 * Propietario lógico: CORE (paso 0.8, DEC-65). Partición 2028 de `audit_logs` (DEC-51 y 80; REQ-CORE-079).
 *
 * Año FIJO, no calculado con el reloj: la misma migración crea lo mismo cuando quiera que se ejecute. Límites en instantes
 * UTC con desplazamiento explícito. Cada versión deja creadas las del año en curso y del siguiente: un año nuevo es una
 * migración nueva.
 *
 * Expand puro: partición nueva. Reversión: `down()` (borra la partición vacía; se niega si tiene datos almacenados).
 */
return new class extends Migration
{
    public function up(): void
    {
        OrganizationSchema::partition('audit_logs', 'audit_logs_2028', '2028-01-01 00:00:00+00', '2029-01-01 00:00:00+00');
    }

    public function down(): void
    {
        OrganizationSchema::dropIfWithoutStorage('audit_logs_2028');
    }
};
