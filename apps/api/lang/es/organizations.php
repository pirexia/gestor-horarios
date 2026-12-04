<?php

return [
    'console' => [
        'option_required' => 'Falta --organization=<public_id>: este comando trabaja con datos de una organización y no tiene organización por defecto.',
        'invalid_format' => 'El valor de --organization no es un identificador público válido.',
        'not_found' => 'No existe ninguna organización con ese identificador público.',
        'resolver_unavailable' => 'El identificador público de organización todavía no se puede resolver: la tabla de organizaciones llega con el paso 0.8.',
    ],
    'scheduler' => [
        'enumerator_unavailable' => 'No se pueden enumerar las organizaciones: la tabla de organizaciones llega con el paso 0.8.',
        'platform_without_bypassrls' => 'La conexión de plataforma no tiene BYPASSRLS: enumerar organizaciones devolvería cero filas en silencio. Revisa DB_PLATFORM_USERNAME y DB_PLATFORM_PASSWORD del planificador.',
        'dispatch_failed' => 'El reparto por organización falló en :failed organización(es); se despachó a :dispatched.',
    ],
    'queue' => [
        'confirm' => 'Se borrarán los trabajos pendientes y fallidos de la organización. ¿Continuar?',
        'cancelled' => 'Purga cancelada: no se ha borrado nada.',
        'reserved_skipped' => 'Se omitieron :count trabajos reservados por un worker (usa --include-reserved para borrarlos también).',
        'unattributable' => 'Hay :count trabajos sin organización atribuible (payload que no es JSON o sin organization_id): la purga solo cubre lo estampado con la organización.',
        'purged' => 'Purga terminada: :jobs trabajos pendientes y :failed_jobs fallidos borrados.',
    ],
];
