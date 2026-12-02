<?php

return [
    'console' => [
        'option_required' => 'Falta --organization=<public_id>: este comando trabalha com dados de uma organização e não tem organização predefinida.',
        'invalid_format' => 'O valor de --organization não é um identificador público válido.',
        'not_found' => 'Não existe nenhuma organização com esse identificador público.',
        'resolver_unavailable' => 'O identificador público da organização ainda não pode ser resolvido: a tabela de organizações chega com o passo 0.8.',
    ],
];
