<?php

declare(strict_types=1);

namespace App\Support\Audit;

use Closure;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Actor, correlación y origen de la ejecución en curso (spec 0.9 DEC-101 y DEC-102; ADR-004 §6; REQ-CORE-089). Servicio
 * `scoped`: el contenedor lo vacía por petición y por trabajo. Cada punto de entrada apila su marco y lo retira al salir.
 *
 * El `request_id` es un ULID en minúsculas que genera el servidor, nunca el cliente.
 *
 * El origen `scheduler` (PA-01) lo marca {@see PlatformAuditOrigin}: el subproceso que lanza `schedule:run` hereda un dato
 * oculto del `Context` de Laravel; una ejecución manual en el mismo contenedor figura como `console`.
 */
final class AuditExecution
{
    /** Formato del `request_id`: el del `CHECK` de `audit_logs`. */
    public const REQUEST_ID_PATTERN = '/^[0-7][0-9a-hjkmnp-tv-z]{25}$/D';

    public const ORIGIN_HTTP = 'http';

    public const ORIGIN_CONSOLE = 'console';

    public const ORIGIN_QUEUE = 'queue';

    /** Tarea que lanza el planificador (PA-01, {@see PlatformAuditOrigin}). */
    public const ORIGIN_SCHEDULER = 'scheduler';

    /** @var list<array{origin: string, requestId: string, actorUserId: int|null, request: Request|null, command: string|null, reads: ReadLedger}> */
    private array $frames = [];

    /** @var array{origin: string, requestId: string, actorUserId: int|null, request: Request|null, command: string|null, reads: ReadLedger}|null */
    private ?array $implicit = null;

    public function __construct(private readonly Application $app) {}

    public static function newRequestId(): string
    {
        return strtolower((string) Str::ulid());
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function runHttp(Request $request, Closure $callback): mixed
    {
        return $this->within(self::frame(self::ORIGIN_HTTP, request: $request), $callback);
    }

    /**
     * Ejecución de un trabajo en cola con el actor y la correlación estampados al encolar. Un valor ausente o mal formado
     * equivale a ausente: actor `sistema` y `request_id` nuevo (ADR-004 §6).
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function runJob(mixed $actorUserId, mixed $requestId, Closure $callback): mixed
    {
        return $this->within(self::frame(
            self::ORIGIN_QUEUE,
            requestId: is_string($requestId) && preg_match(self::REQUEST_ID_PATTERN, $requestId) === 1 ? $requestId : null,
            actorUserId: is_int($actorUserId) && $actorUserId > 0 ? $actorUserId : null,
        ), $callback);
    }

    /**
     * Inicio de un comando de consola. Un comando lanzado desde una petición o un trabajo conserva el actor y la
     * correlación de su punto de entrada.
     */
    public function startCommand(?string $command): void
    {
        $current = $this->frames === [] ? null : $this->frames[array_key_last($this->frames)];

        $this->frames[] = $current !== null && ! in_array($current['origin'], [self::ORIGIN_CONSOLE, self::ORIGIN_SCHEDULER], true)
            ? $current
            : self::frame(PlatformAuditOrigin::isScheduler() ? self::ORIGIN_SCHEDULER : self::ORIGIN_CONSOLE, command: $command);
    }

    public function finishCommand(): void
    {
        array_pop($this->frames);
    }

    public function origin(): string
    {
        return $this->current()['origin'];
    }

    public function requestId(): string
    {
        return $this->current()['requestId'];
    }

    public function command(): ?string
    {
        return $this->current()['command'];
    }

    /** `null` significa actor `sistema`. */
    public function actorUserId(): ?int
    {
        $frame = $this->current();

        return $frame['request'] === null
            ? $frame['actorUserId']
            : $this->app->make(AuditActorResolver::class)->resolve($frame['request']);
    }

    /**
     * Testigo de lectura (ADR-004 §8): la fila `read` de ese objeto está escrita en esta ejecución. Solo lo registra
     * {@see AuditRecorder::recordRead()} después del `INSERT`, y muere con la petición o el trabajo.
     */
    public function rememberRead(string $alias, int $id): void
    {
        $this->current()['reads']->add($alias, $id);
    }

    public function hasRead(string $alias, int $id): bool
    {
        return $this->current()['reads']->has($alias, $id);
    }

    /** Verdadero si esta ejecución llegó a escribir alguna fila `read`, aunque después se haya revertido. */
    public function performedReads(): bool
    {
        return $this->current()['reads']->performed();
    }

    /** Tras una reversión, las filas `read` pueden haber desaparecido: ningún testigo anterior sigue valiendo. */
    public function forgetReads(): void
    {
        foreach ($this->frames as $frame) {
            $frame['reads']->forget();
        }
        if ($this->implicit !== null) {
            $this->implicit['reads']->forget();
        }
    }

    /** Verdadero mientras haya un marco de trabajo en cola: entre dos trabajos del worker sería estado residual. */
    public function inJob(): bool
    {
        foreach ($this->frames as $frame) {
            if ($frame['origin'] === self::ORIGIN_QUEUE) {
                return true;
            }
        }

        return false;
    }

    /**
     * @template T
     *
     * @param  array{origin: string, requestId: string, actorUserId: int|null, request: Request|null, command: string|null, reads: ReadLedger}  $frame
     * @param  Closure(): T  $callback
     * @return T
     */
    private function within(array $frame, Closure $callback): mixed
    {
        $depth = count($this->frames);
        $this->frames[] = $frame;

        try {
            return $callback();
        } finally {
            array_splice($this->frames, $depth);
        }
    }

    /** @return array{origin: string, requestId: string, actorUserId: int|null, request: Request|null, command: string|null, reads: ReadLedger} */
    private function current(): array
    {
        if ($this->frames !== []) {
            return $this->frames[array_key_last($this->frames)];
        }

        // Código que corre sin punto de entrada declarado (planificador en línea, semillas, tests): actor `sistema`.
        return $this->implicit ??= self::frame($this->app->runningInConsole() ? self::ORIGIN_CONSOLE : self::ORIGIN_HTTP);
    }

    /** @return array{origin: string, requestId: string, actorUserId: int|null, request: Request|null, command: string|null, reads: ReadLedger} */
    private static function frame(string $origin, ?string $requestId = null, ?int $actorUserId = null, ?Request $request = null, ?string $command = null): array
    {
        return [
            'origin' => $origin,
            'requestId' => $requestId ?? self::newRequestId(),
            'actorUserId' => $actorUserId,
            'request' => $request,
            'command' => $command,
            'reads' => new ReadLedger,
        ];
    }
}
