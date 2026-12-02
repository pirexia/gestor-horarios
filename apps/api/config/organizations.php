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
    */
    'shared_tables' => [
        'migrations' => 'framework',
        'jobs' => 'framework',
        'job_batches' => 'framework',
        'failed_jobs' => 'framework',
    ],

    /*
    | Funciones `SECURITY DEFINER` permitidas (REQ-CORE-036), con su nombre cualificado. Deben fijar
    | `search_path`. La de inicio de sesión (ADR-002 D5) se registra aquí en el paso 1.2.
    */
    'security_definer_functions' => [],

];
