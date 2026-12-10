<?php

return [
    'console' => [
        'platform_trail_unavailable' => 'No se puede escribir el rastro de auditoría de plataforma, así que la operación no se ha ejecutado. Revisa los privilegios de horarios_platform sobre platform_audit_logs y la conexión de plataforma, y repite.',
        'platform_trail_finish_failed' => 'La operación se ha ejecutado, pero no se pudo escribir su fila de fin en el rastro de auditoría de plataforma. Lo hecho no se deshace: revisa el rastro y el registro técnico (audit.write_failed).',
        'platform_trail_in_transaction' => 'La fila del rastro de plataforma debe confirmarse antes de la operación, fuera de una transacción abierta de la conexión de plataforma.',
        'queue_command_vetoed' => '«:command» está vetado: opera sobre todas las organizaciones sin dejar rastro de auditoría de plataforma. Usa «:alternative», que sí queda auditado.',
    ],
];
