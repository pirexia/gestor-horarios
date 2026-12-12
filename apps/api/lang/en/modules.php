<?php

return [
    // Module registry validations (spec 0.10, REQ-CORE-902). :module is the module code.
    'registry' => [
        'duplicate_code' => 'Module ":module": the code is already registered by another module.',
        'code_format' => 'Module ":module": the code must be 2 to 8 uppercase letters (A-Z).',
        'unknown_dependency' => 'Module ":module": it depends on ":detail", which is not registered.',
        'dependency_cycle' => 'Module ":module": its dependencies form a cycle (:detail).',
        'essential_depends_on_optional' => 'Module ":module": it is essential and depends on ":detail", which is not.',
        'permission_key_format' => 'Module ":module": the permission key ":detail" does not follow the lowercase module.resource.action format.',
        'permission_key_prefix' => 'Module ":module": the permission key ":detail" does not start with the lowercase module code.',
        'scopes_empty' => 'Module ":module": the permission ":detail" does not declare any applicable scope.',
        'scope_unknown' => 'Module ":module": the permission ":detail" is not a supported scope (organizacion, branch, equipo or propio).',
    ],
    // Responses of the provisional module middleware aliases (spec 0.10, DEC-131): they always deny and reveal no data.
    'denied' => [
        'permission' => 'You do not have permission to perform this action.',
        'module_disabled' => 'This module is not available.',
    ],
];
