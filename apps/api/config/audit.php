<?php

/*
|--------------------------------------------------------------------------
| Auditoría transversal (INV-003; spec 0.9; ADR-004 §1 y §12)
|--------------------------------------------------------------------------
|
| Núcleo del registro de `App\Support\Audit\AuditRegistry`. Desde el 1.1 cada módulo añade lo suyo en su proveedor
| (alias con modelo, eventos y cobertura). Ampliar o relajar este fichero lo revisa `security-reviewer`.
|
*/

return [

    /*
    | Alias por tabla (DEC-94): es lo que guarda `audit_logs.auditable_type`. No cambia nunca una vez usado. El modelo,
    | cuando exista, se registra con el mismo alias.
    */
    'types' => [
        'organizations' => 'organization',
        'branches' => 'branch',
        'people' => 'person',
        'users' => 'user',
        'user_identities' => 'user_identity',
        'roles' => 'role',
        'role_permissions' => 'role_permission',
        'role_assignments' => 'role_assignment',
        'module_subscriptions' => 'module_subscription',
    ],

    /*
    | Registro cerrado de eventos (DEC-95, DEC-97): código => claves admitidas de `context` con su tipo (`code`, `int`,
    | `bool`, `ulid`). `origin` y `command` los pone el sistema en todos.
    */
    'events' => [
        'created' => [],
        'updated' => [],
        'deleted' => [],
        'restored' => [],
        // Lectura sensible (REQ-CORE-091): solo la escribe `AuditRecorder::recordRead()`.
        'read' => ['purpose' => 'code'],
        // Sincronización de plantillas (REQ-CORE-094): solo la escribe `roles:sync-templates`; `origin` y `command` los pone el sistema.
        'role_permissions.synced' => [],
    ],

    /*
    | Registro cerrado de eventos del RASTRO DE PLATAFORMA (`platform_audit_logs`; REQ-CORE-093, DEC-97, DEC-115; ADR-004 §10):
    | código => claves admitidas de `context` con su tipo (`code`, `int`, `bool`, `ulid`). `origin` y `command` los pone el
    | sistema. Nunca identificadores de trabajos ni payloads. Los recuentos de `queue:*` y de la poda son la DIFERENCIA de
    | filas de `failed_jobs` o `job_batches` antes y después de ejecutar: APROXIMADOS si hay workers u otros procesos
    | escribiendo en esas tablas a la vez (un fallo nuevo reduce la diferencia). `exit_code` es el código de salida.
    */
    'platform_events' => [
        'queue.purge_started' => ['include_reserved' => 'bool'],
        'queue.purge_finished' => [
            'jobs_deleted' => 'int', 'failed_jobs_deleted' => 'int', 'reserved_skipped' => 'int', 'unattributable' => 'int',
            'include_reserved' => 'bool',
        ],
        'queue.retry_started' => [],
        'queue.retry_finished' => ['failed_jobs_before' => 'int', 'failed_jobs_after' => 'int', 'failed_jobs_removed' => 'int', 'exit_code' => 'int'],
        'queue.forget_started' => [],
        'queue.forget_finished' => ['failed_jobs_before' => 'int', 'failed_jobs_after' => 'int', 'failed_jobs_removed' => 'int', 'exit_code' => 'int'],
        'queue.flush_started' => [],
        'queue.flush_finished' => ['failed_jobs_before' => 'int', 'failed_jobs_after' => 'int', 'failed_jobs_removed' => 'int', 'exit_code' => 'int'],
        'queue.prune_failed_started' => ['retention_hours' => 'int'],
        'queue.prune_failed_finished' => ['failed_jobs_before' => 'int', 'failed_jobs_after' => 'int', 'failed_jobs_removed' => 'int', 'exit_code' => 'int'],
        'queue.prune_batches_started' => ['retention_hours' => 'int'],
        'queue.prune_batches_finished' => ['job_batches_before' => 'int', 'job_batches_after' => 'int', 'job_batches_removed' => 'int', 'exit_code' => 'int'],
    ],

    /*
    | Tablas COMPARTIDAS en las que escribe `horarios_platform` (REQ-CORE-058 (e), REQ-CORE-093): tabla => paso y lista
    | cerrada de privilegios de escritura de la plataforma. Las de colas se auditan con las filas de inicio y fin de
    | `PlatformQueueAudit` y de la purga; `platform_audit_logs` es el propio rastro. Un privilegio de más, o una tabla
    | compartida que la plataforma pueda escribir y no figure aquí, hace fallar el test.
    */
    'platform_tables' => [
        'platform_audit_logs' => ['step' => '0.9 (rastro de plataforma)', 'privileges' => ['horarios_platform' => [
            'INSERT:actor_host', 'INSERT:actor_os_user', 'INSERT:actor_type', 'INSERT:affected_organization_id', 'INSERT:context',
            'INSERT:event', 'INSERT:occurred_at', 'INSERT:request_id',
        ]]],
        'jobs' => ['step' => '0.7 (purga por organización; filas `queue.purge_*`)', 'privileges' => ['horarios_platform' => ['DELETE']]],
        'failed_jobs' => ['step' => '0.7 (purga, poda, `queue:forget`, `queue:flush`, `queue:retry`)', 'privileges' => ['horarios_platform' => ['DELETE']]],
        'job_batches' => ['step' => '0.7 (poda de lotes)', 'privileges' => ['horarios_platform' => ['DELETE']]],
    ],

    /*
    | Registro cerrado de finalidades de lectura sensible (spec 0.9 §5.4.1). Cada módulo añade las suyas (el primero, 1.14).
    */
    'purposes' => [],

    /*
    | Cupo de lecturas sensibles por usuario y organización, por minuto (DEC-114). Mínimo 1. Cifra operativa [A MEDIR].
    */
    'read_quota_per_minute' => env('AUDIT_READ_QUOTA_PER_MINUTE', 30),

    /*
    | Mapa de cobertura (DEC-118, REQ-CORE-058): toda tabla de organización y la raíz, con una o varias vías:
    |  - modelo:     alias de un modelo `Auditable`.
    |  - explicita:  ficheros de `app/Support` que escriben sin modelo y auditan con `AuditRecorder`.
    |  - plataforma: escribe `horarios_platform` y audita en el rastro de plataforma.
    |  - pendiente:  paso que la auditará y, en lista cerrada, los ÚNICOS privilegios de escritura admitidos hoy
    |                (`INSERT`, `DELETE`, `UPDATE:columna`), por rol (ADR-004 §12, Q-04).
    | `audit_logs` queda fuera: es el rastro.
    */
    'coverage' => [
        'users' => ['pendiente' => ['step' => '1.1 y 1.2', 'privileges' => ['horarios_app' => [
            'INSERT', 'UPDATE:email', 'UPDATE:email_normalized', 'UPDATE:locale', 'UPDATE:status', 'UPDATE:updated_at',
        ]]]],
        'user_identities' => ['pendiente' => ['step' => '1.2 y 1.4', 'privileges' => ['horarios_app' => [
            'DELETE', 'INSERT', 'UPDATE:linked_at', 'UPDATE:updated_at',
        ]]]],
        /*
        | Roles de sistema: `roles:sync-templates` audita una fila por rol modificado (REQ-CORE-094). Los roles propios
        | siguen `pendiente` hasta el editor de roles (1.5); cada vía de una tabla se evalúa por separado.
        */
        'role_permissions' => [
            'explicita' => ['app/Support/Console/SyncRoleTemplates.php'],
            'pendiente' => [
                'step' => '1.5 (roles propios)',
                'privileges' => ['horarios_app' => [
                    'DELETE', 'INSERT', 'UPDATE:permission_id', 'UPDATE:role_id', 'UPDATE:scope', 'UPDATE:updated_at',
                ]],
            ],
        ],
        'role_assignments' => ['pendiente' => ['step' => '1.4 y 1.5', 'privileges' => ['horarios_app' => [
            'DELETE', 'INSERT',
        ]]]],
        'roles' => ['pendiente' => ['step' => '1.5 y 1.6', 'privileges' => ['horarios_app' => [
            'INSERT', 'UPDATE:deleted_at', 'UPDATE:name', 'UPDATE:name_key', 'UPDATE:system_key', 'UPDATE:updated_at',
        ]]]],
        'branches' => ['pendiente' => ['step' => '1.1', 'privileges' => ['horarios_app' => [
            'INSERT', 'UPDATE:country_code', 'UPDATE:deleted_at', 'UPDATE:municipality_code', 'UPDATE:name',
            'UPDATE:region_code', 'UPDATE:timezone', 'UPDATE:updated_at',
        ]]]],
        'people' => ['pendiente' => ['step' => '1.1', 'privileges' => ['horarios_app' => [
            'INSERT', 'UPDATE:deleted_at', 'UPDATE:family_name', 'UPDATE:given_name', 'UPDATE:updated_at',
        ]]]],
        'organizations' => [
            'pendiente' => ['step' => '1.1 (nombre e idioma)', 'privileges' => ['horarios_app' => [
                'UPDATE:default_locale', 'UPDATE:name', 'UPDATE:updated_at',
            ]]],
            'plataforma' => ['step' => '1.6 (estado)'],
        ],
        'module_subscriptions' => [
            'pendiente' => ['step' => '1.1 (activar y desactivar)', 'privileges' => ['horarios_app' => [
                'UPDATE:enabled', 'UPDATE:enabled_changed_at', 'UPDATE:updated_at',
            ]]],
            'plataforma' => ['step' => '1.6 (alta, DEC-119)'],
        ],
    ],

    /*
    | Clasificación de cada fichero de `app/Support` que usa construcciones privilegiadas (la lista cerrada
    | `T17_SUPPORT_EXPECTED`, ADR-004 §12 y Q-03): las tablas de organización que ESCRIBE; vacío, no escribe ninguna.
    */
    'support_files' => [
        'app/Support/Audit/AuditRecorder.php' => ['audit_logs'],
        'app/Support/Audit/GuardsAuditedWrites.php' => [],
        'app/Support/Audit/PlatformAuditRecorder.php' => [],
        'app/Support/Console/PurgeOrganizationQueue.php' => [],
        'app/Support/Console/SyncRoleTemplates.php' => ['role_permissions'],
        'app/Support/Database/DatabasePing.php' => [],
        'app/Support/Database/OrganizationSchema.php' => [],
        'app/Support/Database/PlatformConnectionForbidden.php' => [],
        'app/Support/Database/PlatformConnectionGuard.php' => [],
        'app/Support/Database/PostgresServerVersion.php' => [],   // solo lee server_version_num (REQ-CORE-933)
        'app/Support/Health/RedisPing.php' => [],
        'app/Support/Organization/BelongsToOrganization.php' => [],
        'app/Support/Organization/Cache/OrganizationCacheGuard.php' => [],
        'app/Support/Organization/DatabaseActiveOrganizations.php' => [],
        'app/Support/Organization/DatabaseOrganizationResolver.php' => [],
        'app/Support/Organization/OrganizationBuilder.php' => [],
        'app/Support/Organization/OrganizationScope.php' => [],
        'app/Support/Organization/PlatformActiveOrganizations.php' => [],
        'app/Support/Queue/Failed/SanitizingFailedJobProvider.php' => [],
        'app/Support/Queue/OrganizationQueue.php' => [],
    ],

    /*
    | Nombres de tabla que aparecen entre comillas en `app/Support` SIN ser una escritura (comprobación complementaria de
    | REQ-CORE-058 (d)): constantes de esquema y lecturas. Lista cerrada.
    */
    'support_literals' => [
        'app/Support/Database/OrganizationSchema.php' => ['module_subscriptions', 'organizations', 'role_permissions'],
        'app/Support/Console/SyncRoleTemplates.php' => ['roles'],
    ],

];
