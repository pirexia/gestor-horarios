<?php

return [
    // Nombres de los roles de sistema (`roles.name_key`, PLAN-IMPLEMENTACION §5.2; REQ-PERM-002).
    'system' => [
        'admin_organizacion' => 'Organization administrator',
        'rrhh' => 'HR / People',
        'admin_branch' => 'Branch administrator',
        'gestor_equipo' => 'Team manager',
        'coordinador_guardias' => 'On-call coordinator',
        'empleado' => 'Employee',
        'auditor_dpo' => 'Auditor / DPO',
        'visualizador' => 'Viewer',
    ],
    'console' => [
        'lock_busy' => 'Another template synchronization is already running. Nothing was written: wait for it to finish and run it again.',
        'invalid_template_grant' => 'Template ":role" grants permission ":permission" with scope ":scope", which it does not allow. Nothing was written in any organization.',
        'platform_unavailable' => 'The platform connection does not have the expected role (horarios_platform with BYPASSRLS): listing organizations would silently return no rows. Check its credentials in the process running the command. Nothing was written.',
        'organization_failed' => 'Synchronization failed for the organization with internal ID :id (:error). Its changes were rolled back; the other organizations continue.',
        'system_roles_missing' => 'The organization with internal ID :id is missing system roles (:roles). The existing ones were synchronized; this command does not create roles.',
        'summary' => 'Role templates: :synced organizations synchronized, :skipped skipped because of their status, :failed with errors and :incomplete without all their system roles. Grants: :added added, :changed changed and :removed removed.',
    ],
];
