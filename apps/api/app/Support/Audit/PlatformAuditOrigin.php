<?php

declare(strict_types=1);

namespace App\Support\Audit;

use Illuminate\Support\Facades\Context;

/**
 * ¿Lo lanzó el planificador o una persona en consola? (spec 0.9 DEC-102 y §5.6.5; ADR-004 PA-01.)
 *
 * Mecanismo verificado: `schedule:run` pasa a cada tarea de comando que lanza, como subproceso, el `Context` de Laravel
 * serializado en la variable de entorno `__LARAVEL_CONTEXT` (`Event::execute()`), y el subproceso lo hidrata al arrancar. La
 * tarea se marca con un dato OCULTO (no sale en los registros) en su retrollamada `before()`, que corre en el proceso del
 * planificador justo antes de lanzar el subproceso. Una ejecución manual en el mismo contenedor no recibe esa variable, así
 * que figura como `consola`. Es una marca de procedencia, no una credencial: quien controla el entorno del proceso ya es
 * un operador de confianza (el rastro lleva además el usuario del sistema operativo y el *host*).
 */
final class PlatformAuditOrigin
{
    private const KEY = 'audit.origin';

    private const SCHEDULER = 'scheduler';

    /** Marca el contexto del proceso actual: lo heredan los subprocesos que lance (la tarea programada). */
    public static function markScheduler(): void
    {
        Context::addHidden(self::KEY, self::SCHEDULER);
    }

    public static function isScheduler(): bool
    {
        return Context::getHidden(self::KEY) === self::SCHEDULER;
    }
}
