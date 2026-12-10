<?php

/*
|--------------------------------------------------------------------------
| Registro de idiomas de la API (D-18, DEC-104, REQ-CORE-095)
|--------------------------------------------------------------------------
|
| Única fuente de los idiomas de la API: código BCP-47 (el de la web, `apps/web/src/i18n/languages.ts`) => directorio de
| `lang/`. Añadir un idioma es añadir una línea aquí y su directorio. Formato deliberadamente plano (una línea
| `'<código>' => '<directorio>',` dentro de `languages`) para que `lint:i18n` de la web lo lea sin ejecutar PHP (DEC-108).
|
*/

return [
    // Idioma por defecto: código del registro (es-ES, D-18).
    'default' => 'es-ES',

    'languages' => [
        'es-ES' => 'es',
        'en' => 'en',
        'pt-PT' => 'pt_PT',
    ],
];
