<?php

use Tests\Concerns\RefreshesDatabaseAsOwner;
use Tests\TestCase;

pest()->extend(TestCase::class)->in('Feature');

// Pruebas de aislamiento (ADR-002 §9): PostgreSQL real, migraciones como horarios_owner, test como horarios_app.
pest()->use(RefreshesDatabaseAsOwner::class)->in('Feature/Core');
