<?php

declare(strict_types=1);

namespace App\Support\Audit;

use App\Support\Database\PlatformConnectionGuard;
use App\Support\Time\Clock;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use PDOException;

/**
 * Único escritor de `platform_audit_logs` (spec 0.9 §5.6 y §6.2; ADR-004 §10; REQ-CORE-093; INV-003). Solo con la conexión
 * de plataforma (la guarda sigue vetándola en HTTP y en trabajos de organización) y sin `id` ni `created_at`, que fija la
 * base de datos (DEC-116).
 *
 * No sirve {@see AuditRecorder}: éste exige contexto de organización y escribe `audit_logs`. Aquí no hay organización que
 * fijar: la afectada se indica a mano y puede estar en cualquier estado (DEC-119).
 *
 * Modo de transacción: FILA CONFIRMADA ANTES (o después) de una operación de plataforma, en su propia sentencia con
 * confirmación automática; un `INSERT` dentro de una transacción abierta de la conexión se rechaza, porque no estaría
 * confirmado cuando empiece el primer borrado. El modo «misma transacción que la escritura que audita» (alta de
 * suscripciones, 1.6, DEC-119) lo añade el paso que lo necesite.
 *
 * Las filas no llevan identificadores de trabajos ni payloads: el `context` es una lista cerrada por evento (DEC-97).
 */
final class PlatformAuditRecorder
{
    public const FAILED_CATEGORY = 'audit.write_failed';

    public const ACTOR_CONSOLE = 'consola';

    public const ACTOR_SYSTEM = 'sistema';

    /** Tablas cuyas filas se pueden contar (recuentos de `queue:*` y de la poda): lista cerrada. */
    private const COUNTABLE = ['failed_jobs', 'job_batches'];

    public function __construct(
        private readonly AuditRegistry $registry,
        private readonly AuditExecution $execution,
        private readonly Clock $clock,
        private readonly DatabaseManager $db,
    ) {}

    /** Procedencia de la ejecución en curso: actor, origen, comando y correlación. */
    public function stamp(): PlatformAuditStamp
    {
        $scheduler = PlatformAuditOrigin::isScheduler();
        $command = $this->execution->command();

        return new PlatformAuditStamp(
            actorType: $scheduler ? self::ACTOR_SYSTEM : self::ACTOR_CONSOLE,
            origin: $scheduler ? AuditExecution::ORIGIN_SCHEDULER : AuditExecution::ORIGIN_CONSOLE,
            command: AuditChanges::isCode($command) ? (string) $command : null,
            requestId: $this->execution->requestId(),
        );
    }

    /**
     * Inserta y CONFIRMA una fila. Si no se puede (sin privilegio, base de datos caída, error de formato), registra el fallo
     * (clase y SQLSTATE, nunca valores) y lanza {@see PlatformAuditUnavailable}: quien llama no ejecuta la operación.
     *
     * @param  array<array-key, mixed>  $context  solo las claves del evento en el registro
     *
     * @throws InvalidAuditData evento o clave de `context` fuera del registro, o valor no admitido (error de programación)
     * @throws PlatformAuditUnavailable
     */
    public function recordConfirmed(string $event, ?int $affectedOrganizationId = null, array $context = [], ?PlatformAuditStamp $stamp = null): void
    {
        $stamp ??= $this->stamp();
        $payload = $this->contextFor($event, $stamp, $context);

        try {
            $connection = $this->db->connection(PlatformConnectionGuard::CONNECTION);
            if ($connection->transactionLevel() > 0) {
                throw PlatformAuditUnavailable::inTransaction();
            }

            $connection->table('platform_audit_logs')->insert([
                'occurred_at' => $this->clock->now()->format('Y-m-d H:i:s.uP'),
                'actor_type' => $stamp->actorType,
                'actor_os_user' => self::osUser(),
                'actor_host' => self::host(),
                'event' => $event,
                'affected_organization_id' => $affectedOrganizationId,
                'context' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'request_id' => $stamp->requestId,
            ]);
        } catch (QueryException|PDOException $e) {
            // Sin mensaje ni valores: solo la clase y el SQLSTATE.
            Log::error(self::FAILED_CATEGORY, ['event.category' => self::FAILED_CATEGORY, 'trail' => 'platform', 'exception' => $e::class, 'sqlstate' => (string) $e->getCode()]);

            throw PlatformAuditUnavailable::atStart();
        }
    }

    /**
     * Recuento de filas de una tabla de colas, con la conexión de plataforma: la diferencia entre antes y después mide lo que
     * hizo un comando, sin leer identificadores ni payloads. APROXIMADO si otro proceso escribe en la tabla a la vez.
     *
     * @throws PlatformAuditUnavailable
     */
    public function countRows(string $table): int
    {
        if (! in_array($table, self::COUNTABLE, true)) {
            throw new InvalidArgumentException("Tabla no contable: «{$table}».");
        }

        try {
            return $this->db->connection(PlatformConnectionGuard::CONNECTION)->table($table)->count();
        } catch (QueryException|PDOException $e) {
            Log::error(self::FAILED_CATEGORY, ['event.category' => self::FAILED_CATEGORY, 'trail' => 'platform', 'exception' => $e::class, 'sqlstate' => (string) $e->getCode()]);

            throw PlatformAuditUnavailable::atStart();
        }
    }

    /** Usuario del sistema operativo de quien ejecuta el proceso. */
    public static function osUser(): string
    {
        $info = function_exists('posix_getpwuid') ? posix_getpwuid(posix_geteuid()) : false;

        return mb_substr(is_array($info) ? $info['name'] : get_current_user(), 0, 64);
    }

    public static function host(): string
    {
        return mb_substr((string) gethostname(), 0, 255);
    }

    /**
     * `context` con lista cerrada por evento (DEC-97); `origin` y `command` los pone el sistema, nunca el llamante.
     *
     * @param  array<array-key, mixed>  $context
     * @return array<string, int|bool|string>
     */
    private function contextFor(string $event, PlatformAuditStamp $stamp, array $context): array
    {
        $keys = $this->registry->platformContextKeys($event)
            ?? throw new InvalidAuditData("Evento fuera del registro de plataforma: «{$event}».");

        $result = ['origin' => $stamp->origin];
        if ($stamp->command !== null) {
            $result['command'] = $stamp->command;
        }

        foreach ($context as $key => $value) {
            if (! AuditChanges::isContextValue($keys[$key] ?? null, $value)) {
                throw new InvalidAuditData("Clave de context no admitida o con un valor no admitido en el evento «{$event}»: «{$key}».");
            }
            $result[(string) $key] = $value;
        }

        return $result;
    }
}
