<?php

/*
|--------------------------------------------------------------------------
| Aislamiento por organización (ADR-002, paso 0.7)
|--------------------------------------------------------------------------
|
| Una tabla es de organización por defecto: lleva `organization_id`, RLS forzada y se crea con
| `App\Support\Database\OrganizationSchema`. Solo se exime a las tablas de este registro, que no pueden
| llevar `organization_id` (nombre reservado a la columna de propiedad; las referencias desde tablas de
| plataforma se llaman `affected_organization_id`). El test de catálogo (REQ-CORE-034) falla si una tabla
| no es ninguna de las dos cosas. Ampliar este registro exige aprobación del usuario.
|
*/

return [

    /*
    | Tablas compartidas: nombre => categoría.
    |  - framework: infraestructura de Laravel (colas, migraciones). Las de colas se recortan en privilegios
    |    y se compensan con el contrato de jobs (ADR-002 §7.5).
    |  - catalogo: datos de referencia de solo lectura para las organizaciones (países, zonas horarias,
    |    festivos nacionales). Se añaden con la migración que las crea.
    |  - raiz: `organizations` (la fila ES la organización): sin `organization_id` pero con RLS forzada por `id`.
    |  - plataforma: rastro de las operaciones de plataforma (`platform_audit_logs`, 0.9, DEC-111): sin `organization_id`
    |    (la organización afectada va en `affected_organization_id`, sin FK) y sin RLS; solo `INSERT` por columna de
    |    `horarios_platform`; la lectura llega con el backoffice (1.6).
    */
    'shared_tables' => [
        'migrations' => 'framework',
        'jobs' => 'framework',
        'job_batches' => 'framework',
        'failed_jobs' => 'framework',
        'organizations' => 'raiz',
        'modules' => 'catalogo',
        'permissions' => 'catalogo',
        'role_templates' => 'catalogo',
        'role_template_permissions' => 'catalogo',
        'platform_audit_logs' => 'plataforma',
    ],

    /*
    | Funciones `SECURITY DEFINER` permitidas (REQ-CORE-036), con su nombre cualificado. Deben fijar
    | `search_path`. La de inicio de sesión (ADR-002 D5) se registra aquí en el paso 1.2.
    */
    'security_definer_functions' => [],

    /*
    | Lista cerrada de jobs de plataforma (ADR-002 §7.2, DEC-35): FQCN con `::class` (Larastan detecta una clase
    | inexistente). Son los únicos trabajos en cola que corren SIN contexto de organización y pueden usar
    | `pgsql_platform`; todo lo demás es de organización y sin `organization_id` en el payload falla sin ejecutarse
    | (REQ-CORE-040). Vacía en el 0.7: el `TestCase` añade el job de sonda. Cada clase implementa `PlatformJob`, y un
    | test de arquitectura (REQ-CORE-041) exige que lista e interfaz coincidan. Ampliarla exige aprobación del usuario.
    */
    'platform_jobs' => [],

    'queue' => [
        /*
        | Retención, en horas, de `failed_jobs` y `job_batches` antes de la poda diaria del planificador (DEC-36, ADR-002
        | §7.7, REQ-CORE-014 y 045). 168 h = 7 días. Se lee de aquí, nunca se escribe en `routes/console.php`. Mínimo 1: un
        | valor vacío, no numérico o 0 daría `--hours=0` y la poda borraría todos los fallos y lotes sin terminar.
        */
        'retention_hours' => max(1, (int) env('QUEUE_RETENTION_HOURS', 168)),

        /*
        | Longitud máxima, en bytes, de `failed_jobs.exception` tras el saneado (DEC-38). Cifra operativa, no legal:
        | caben la clase, el SQLSTATE, el SQL sin valores y la traza de un job típico. Se revisa con fallos reales.
        */
        'failed_exception_max_bytes' => (int) env('QUEUE_FAILED_EXCEPTION_MAX_BYTES', 16384),
    ],

];
