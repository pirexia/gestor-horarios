<?php

return [
    'console' => [
        'option_required' => 'Falta --organization=<public_id>: este comando trabaja con datos de una organización y no tiene organización por defecto.',
        'invalid_format' => 'El valor de --organization no es un identificador público válido.',
        'not_found' => 'No existe ninguna organización con ese identificador público.',
        'resolver_unavailable' => 'El identificador público de organización todavía no se puede resolver: la tabla de organizaciones llega con el paso 0.8.',
    ],
];
