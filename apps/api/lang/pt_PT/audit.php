<?php

return [
    'console' => [
        'platform_trail_unavailable' => 'Não é possível escrever o registo de auditoria da plataforma, pelo que a operação não foi executada. Verifique os privilégios de horarios_platform sobre platform_audit_logs e a ligação de plataforma, e repita.',
        'platform_trail_finish_failed' => 'A operação foi executada, mas não foi possível escrever a sua linha de fim no registo de auditoria da plataforma. O que foi feito não é desfeito: verifique o registo e o registo técnico (audit.write_failed).',
        'platform_trail_in_transaction' => 'A linha do registo da plataforma tem de ser confirmada antes da operação, fora de uma transação aberta da ligação de plataforma.',
        'queue_command_vetoed' => '«:command» está vetado: atua sobre todas as organizações sem deixar rasto de auditoria de plataforma. Utilize «:alternative», que fica auditado.',
    ],
];
