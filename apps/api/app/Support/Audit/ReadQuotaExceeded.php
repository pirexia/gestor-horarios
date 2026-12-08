<?php

declare(strict_types=1);

namespace App\Support\Audit;

use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

/** Cupo de lecturas sensibles superado (DEC-114): `429` con `Retry-After`, sin dato ni fila `read` ni texto visible. */
final class ReadQuotaExceeded extends TooManyRequestsHttpException
{
    public function __construct(int $retryAfter)
    {
        parent::__construct($retryAfter, '');
    }
}
