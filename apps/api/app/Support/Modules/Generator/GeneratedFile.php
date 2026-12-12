<?php

declare(strict_types=1);

namespace App\Support\Modules\Generator;

/** Un fichero que el generador crearía: ruta absoluta y contenido. */
final readonly class GeneratedFile
{
    public function __construct(public string $path, public string $content) {}
}
