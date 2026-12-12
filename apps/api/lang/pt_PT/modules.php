<?php

return [
    // Validações do registo de módulos (spec 0.10, REQ-CORE-902). :module é o código do módulo.
    'registry' => [
        'duplicate_code' => 'Módulo «:module»: o código já está registado por outro módulo.',
        'code_format' => 'Módulo «:module»: o código deve ter de 2 a 8 letras maiúsculas (A-Z).',
        'unknown_dependency' => 'Módulo «:module»: depende de «:detail», que não está registado.',
        'dependency_cycle' => 'Módulo «:module»: as suas dependências formam um ciclo (:detail).',
        'essential_depends_on_optional' => 'Módulo «:module»: é essencial e depende de «:detail», que não o é.',
        'permission_key_format' => 'Módulo «:module»: a chave de permissão «:detail» não cumpre o formato modulo.recurso.acao em minúsculas.',
        'permission_key_prefix' => 'Módulo «:module»: a chave de permissão «:detail» não começa pelo código do módulo em minúsculas.',
        'scopes_empty' => 'Módulo «:module»: a permissão «:detail» não declara nenhum âmbito aplicável.',
        'scope_unknown' => 'Módulo «:module»: a permissão «:detail» não é um âmbito admitido (organizacion, branch, equipo ou propio).',
    ],
    // Respostas dos alias provisórios de middleware de módulo (spec 0.10, DEC-131): negam sempre e não revelam dados.
    'denied' => [
        'permission' => 'Não tem permissão para realizar esta ação.',
        'module_disabled' => 'Este módulo não está disponível.',
    ],
];
