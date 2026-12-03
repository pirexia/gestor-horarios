<?php

declare(strict_types=1);

namespace App\Support\Queue;

use RuntimeException;

/** El reparto por organización terminó con fallos en alguna (las demás sí recibieron su job). */
final class OrganizationDispatchFailed extends RuntimeException
{
    public static function make(int $failed, int $dispatched): self
    {
        return new self(__('organizations.scheduler.dispatch_failed', ['failed' => $failed, 'dispatched' => $dispatched]));
    }
}
