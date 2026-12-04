<?php

return [
    'console' => [
        'option_required' => 'Falta --organization=<public_id>: este comando trabalha com dados de uma organização e não tem organização predefinida.',
        'invalid_format' => 'O valor de --organization não é um identificador público válido.',
        'not_found' => 'Não existe nenhuma organização com esse identificador público.',
        'resolver_unavailable' => 'O identificador público da organização ainda não pode ser resolvido: a tabela de organizações chega com o passo 0.8.',
    ],
    'scheduler' => [
        'enumerator_unavailable' => 'Não é possível enumerar as organizações: a tabela de organizações chega com o passo 0.8.',
        'platform_without_bypassrls' => 'A ligação de plataforma não tem BYPASSRLS: enumerar organizações devolveria zero linhas em silêncio. Verifique DB_PLATFORM_USERNAME e DB_PLATFORM_PASSWORD do agendador.',
        'dispatch_failed' => 'A distribuição por organização falhou em :failed organização(ões); foram despachadas :dispatched.',
    ],
    'queue' => [
        'confirm' => 'Serão eliminados os trabalhos pendentes e falhados da organização. Continuar?',
        'cancelled' => 'Purga cancelada: nada foi eliminado.',
        'reserved_skipped' => 'Foram ignorados :count trabalhos reservados por um worker (use --include-reserved para os eliminar também).',
        'unattributable' => 'Existem :count trabalhos sem organização atribuível (payload que não é JSON ou sem organization_id): a purga apenas cobre o que está carimbado com a organização.',
        'purged' => 'Purga concluída: :jobs trabalhos pendentes e :failed_jobs falhados eliminados.',
    ],
];
