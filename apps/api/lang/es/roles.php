<?php

return [
    // Nombres de los roles de sistema (`roles.name_key`, PLAN-IMPLEMENTACION §5.2; REQ-PERM-002).
    'system' => [
        'admin_organizacion' => 'Administrador de organización',
        'rrhh' => 'RRHH / People',
        'admin_branch' => 'Administrador de branch',
        'gestor_equipo' => 'Gestor de equipo',
        'coordinador_guardias' => 'Coordinador de guardias',
        'empleado' => 'Empleado',
        'auditor_dpo' => 'Auditor / DPO',
        'visualizador' => 'Visualizador',
    ],
    'console' => [
        'lock_busy' => 'Ya hay otra ejecución de la sincronización de plantillas en curso. No se ha escrito nada: espera a que termine y repite.',
        'invalid_template_grant' => 'La plantilla «:role» concede el permiso «:permission» con el ámbito «:scope», que no admite. No se ha escrito nada en ninguna organización.',
        'platform_unavailable' => 'La conexión de plataforma no tiene el rol previsto (horarios_platform con BYPASSRLS): enumerar organizaciones devolvería cero filas en silencio. Revisa sus credenciales en el proceso que ejecuta el comando. No se ha escrito nada.',
        'organization_failed' => 'Falló la sincronización de la organización con ID interno :id (:error). Sus cambios se han revertido; las demás organizaciones continúan.',
        'system_roles_missing' => 'A la organización con ID interno :id le faltan roles de sistema (:roles). Se han sincronizado los que tiene; este comando no crea roles.',
        'summary' => 'Plantillas de rol: :synced organizaciones sincronizadas, :skipped omitidas por su estado, :failed con error y :incomplete sin todos sus roles de sistema. Concesiones: :added altas, :changed cambios y :removed bajas.',
    ],
];
