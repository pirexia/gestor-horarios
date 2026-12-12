<?php

declare(strict_types=1);

namespace App\Support\Modules\Generator;

use InvalidArgumentException;

/** La petición de `make:module` no es válida: lleva TODOS los errores (traducidos) y no se ha escrito nada. */
final class InvalidModuleRequest extends InvalidArgumentException
{
    /** @param  non-empty-list<string>  $messages */
    public function __construct(public readonly array $messages)
    {
        parent::__construct(implode("\n", $messages));
    }
}
