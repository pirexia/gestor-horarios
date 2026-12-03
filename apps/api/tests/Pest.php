<?php

use App\Support\Organization\OrganizationContext;
use Tests\Concerns\RefreshesDatabaseAsOwner;
use Tests\Concerns\RefreshesDatabaseCommitted;
use Tests\Concerns\RunsQueueWorker;
use Tests\TestCase;

pest()->extend(TestCase::class)->in('Feature');

// Pruebas de aislamiento (ADR-002 §9): PostgreSQL real, migraciones como horarios_owner, test como horarios_app.
pest()->use(RefreshesDatabaseAsOwner::class)->in('Feature/Core');

// Pruebas que necesitan transacciones REALES (sin la exterior de RefreshDatabase) o RLS desactivada (spec §6.1, §12.1).
pest()->use(RefreshesDatabaseCommitted::class)->in('Feature/CoreCommitted');

// Worker real en el proceso con la cola `database` (DEC-40): además de las transacciones reales, vacía las tablas de colas.
pest()->use(RunsQueueWorker::class)->in('Feature/CoreCommitted/Queue');

/** Ayudante de test (REQ-CORE-053): actúa como la organización indicada y deja el contexto como estaba. */
function inOrganization(int $organizationId, Closure $callback): mixed
{
    return app(OrganizationContext::class)->runFor($organizationId, $callback);
}
