<?php

declare(strict_types=1);

namespace App\Support\Console;

use App\Support\Organization\OrganizationContext;
use App\Support\Organization\OrganizationResolver;
use App\Support\Organization\OrganizationResolverUnavailable;
use Closure;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Comando de consola que toca datos de una organización (ADR-002 §6.2, REQ-CORE-018, 048 y 049).
 *
 * El comando declara `{--organization= : public_id de la organización}` en su firma y ejecuta su trabajo con
 * `return $this->inOrganization(fn () => …)`. Sin la opción, con un formato inválido o con un `public_id`
 * inexistente termina con código distinto de cero sin leer ni escribir datos de negocio. Nunca hay organización
 * por defecto.
 *
 * @mixin Command
 */
trait RunsInOrganization
{
    /** @param  Closure(): mixed  $callback */
    protected function inOrganization(Closure $callback): int
    {
        $publicId = $this->option('organization');

        if (! is_string($publicId) || $publicId === '') {
            $this->components->error(__('organizations.console.option_required'));

            return self::FAILURE;
        }

        if (! Str::isUlid($publicId)) {
            $this->components->error(__('organizations.console.invalid_format'));

            return self::FAILURE;
        }

        try {
            $organizationId = app(OrganizationResolver::class)->resolve($publicId);
        } catch (OrganizationResolverUnavailable $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        if ($organizationId === null) {
            $this->components->error(__('organizations.console.not_found'));

            return self::FAILURE;
        }

        app(OrganizationContext::class)->runFor($organizationId, $callback);

        return self::SUCCESS;
    }
}
