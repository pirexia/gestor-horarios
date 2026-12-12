<?php

return [
    // Validaciones del registro de módulos (spec 0.10, REQ-CORE-902). :module es el código del módulo.
    'registry' => [
        'duplicate_code' => 'Módulo «:module»: el código ya está registrado por otro módulo.',
        'code_format' => 'Módulo «:module»: el código debe ser de 2 a 8 letras mayúsculas (A-Z).',
        'unknown_dependency' => 'Módulo «:module»: depende de «:detail», que no está registrado.',
        'dependency_cycle' => 'Módulo «:module»: sus dependencias forman un ciclo (:detail).',
        'essential_depends_on_optional' => 'Módulo «:module»: es esencial y depende de «:detail», que no lo es.',
        'permission_key_format' => 'Módulo «:module»: la clave de permiso «:detail» no cumple el formato modulo.recurso.accion en minúsculas.',
        'permission_key_prefix' => 'Módulo «:module»: la clave de permiso «:detail» no empieza por el código del módulo en minúsculas.',
        'scopes_empty' => 'Módulo «:module»: el permiso «:detail» no declara ningún ámbito aplicable.',
        'scope_unknown' => 'Módulo «:module»: el permiso «:detail» no es un ámbito admitido (organizacion, branch, equipo o propio).',
    ],
    // Respuestas de los alias provisionales de middleware (spec 0.10, DEC-131): deniegan siempre y no revelan datos.
    'denied' => [
        'permission' => 'No tienes permiso para realizar esta acción.',
        'module_disabled' => 'Este módulo no está disponible.',
    ],
];
