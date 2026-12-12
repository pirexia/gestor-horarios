<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RefreshesDatabaseAsOwner;

// Paso 0.10 · R-06 y REQ-CORE-910 · Los tests de `tests/Feature/<Modulo>/` reciben PostgreSQL real con las migraciones como
// horarios_owner y la suite como horarios_app (si no, un test de aislamiento de un módulo pasaría sin RLS: un verde falso
// sobre INV-001). `Demo` es el directorio de pruebas del módulo de fixture del mismo nombre; vale para cualquier módulo.

it('REQ-CORE-910 · un test de módulo usa la misma base de datos que Feature/Core (RefreshesDatabaseAsOwner)', function () {
    // RefreshDatabase envuelve cada test en una transacción que revierte: sin ella el nivel sería 0 y nada se aislaría.
    expect(class_uses_recursive($this))->toContain(RefreshesDatabaseAsOwner::class)
        ->and(DB::transactionLevel())->toBeGreaterThan(0);
});

it('REQ-CORE-910 · un test de módulo se ejecuta como horarios_app, con las migraciones aplicadas por horarios_owner', function () {
    expect(DB::selectOne('select current_user as role')->role)->toBe('horarios_app')
        ->and(Schema::hasTable('organizations'))->toBeTrue()
        ->and(DB::selectOne("select tableowner from pg_tables where tablename = 'organizations'")->tableowner)->toBe('horarios_owner');
});

it('REQ-CORE-910 · un test de módulo ve la RLS forzada del núcleo: sin contexto no hay filas de organización', function () {
    $forced = DB::selectOne("select relrowsecurity as enabled, relforcerowsecurity as forced from pg_class where relname = 'branches'");

    expect($forced->enabled)->toBeTrue()->and($forced->forced)->toBeTrue()
        ->and((int) DB::selectOne('select count(*) as n from branches')->n)->toBe(0);
});
