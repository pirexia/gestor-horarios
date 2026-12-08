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
        | TRANSITORIO hasta la entrega 3 del 0.9 (REQ-CORE-094): `roles:sync-templates` ya escribe `role_permissions` de
        | los roles de sistema y todavía no audita. Con la entrega 3 pasa a `explicita` (sistema) y sigue `pendiente`
        | para los roles propios (1.5), como en la spec §5.9.
        */
        'role_permissions' => ['pendiente' => [
            'step' => '0.9 (entrega 3, roles de sistema) y 1.5 (roles propios)',
            'privileges' => ['horarios_app' => [
                'DELETE', 'INSERT', 'UPDATE:permission_id', 'UPDATE:role_id', 'UPDATE:scope', 'UPDATE:updated_at',
            ]],
            'unaudited_writers' => ['app/Support/Console/SyncRoleTemplates.php'],
        ]],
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
        'app/Support/Console/PurgeOrganizationQueue.php' => [],
        'app/Support/Console/SyncRoleTemplates.php' => ['role_permissions'],
        'app/Support/Database/DatabasePing.php' => [],
        'app/Support/Database/OrganizationSchema.php' => [],
        'app/Support/Database/PlatformConnectionForbidden.php' => [],
        'app/Support/Database/PlatformConnectionGuard.php' => [],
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
