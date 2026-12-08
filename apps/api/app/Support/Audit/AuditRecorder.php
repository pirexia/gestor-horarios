<?php

declare(strict_types=1);

namespace App\Support\Audit;

use App\Support\Organization\ForeignOrganizationRecord;
use App\Support\Organization\OrganizationContext;
use App\Support\Organization\OrganizationScope;
use App\Support\Time\Clock;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Único escritor de `audit_logs` (spec 0.9 §5.1 y §5.2; ADR-004 §4 y §7; INV-003). La fila va en la MISMA transacción y
 * conexión que el cambio, sin `id` ni `created_at` (los fija la base de datos, DEC-116). Si no se puede escribir, la
 * excepción se propaga y la transacción no se confirma (DEC-98): no hay auditoría asíncrona ni de «mejor esfuerzo».
 *
 * No hay modelo Eloquent de `audit_logs`: sería auditable de sí mismo.
 */
final class AuditRecorder
{
    public const FAILED_CATEGORY = 'audit.write_failed';

    /** Código de la fila de lectura: solo lo escribe {@see self::recordRead()}. */
    public const READ_EVENT = 'read';

    public function __construct(
        private readonly AuditRegistry $registry,
        private readonly AuditExecution $execution,
        private readonly OrganizationContext $context,
        private readonly Clock $clock,
    ) {}

    /**
     * Evento de negocio explícito sobre un modelo (REQ-CORE-090).
     *
     * @param  array<array-key, mixed>  $changes
     * @param  array<array-key, mixed>  $context
     */
    public function record(Model&Auditable $model, string $event, array $changes = [], array $context = []): void
    {
        if ($event === self::READ_EVENT) {
            throw new InvalidAuditData('Una lectura se registra con recordRead(), no como evento explícito.');
        }
        $id = $this->savedKey($model);

        $entry = $this->prepare($model->getConnection()->getName(), $this->registry->aliasFor($model), $event, AuditChanges::explicit($model, $changes), $context);
        $this->assertSameOrganization($model, $entry);

        $this->write($entry, $id);
    }

    /**
     * Lectura de datos sensibles (spec 0.9 §5.4, DEC-100, DEC-114 y DEC-121; ADR-004 §8; REQ-CORE-091). Se llama ANTES de
     * leer los atributos y después de comprobar permiso y ámbito: sin usuario se deniega, luego se consume el cupo, se
     * escribe la fila `read` (una por objeto, sin `changes`) y solo entonces los atributos quedan accesibles en esta
     * ejecución. La finalidad la declara el endpoint, nunca el cliente.
     *
     * @throws SensitiveReadDenied sin usuario (403)
     * @throws ReadQuotaExceeded cupo superado (429)
     */
    public function recordRead(Model&Auditable $model, string $purpose): void
    {
        $id = $this->savedKey($model);
        if (! $this->registry->hasPurpose($purpose)) {
            throw new InvalidAuditData("Finalidad de lectura fuera del registro de auditoría: «{$purpose}».");
        }
        $alias = $this->registry->aliasFor($model);

        $entry = $this->prepare($model->getConnection()->getName(), $alias, self::READ_EVENT, [], ['purpose' => $purpose]);
        $this->assertSameOrganization($model, $entry);

        if ($entry->actorUserId === null) {
            throw new SensitiveReadDenied;
        }
        app(ReadQuota::class)->consume($entry->organizationId, $entry->actorUserId, $alias);

        $this->write($entry, $id);
        $this->execution->rememberRead($alias, $id);
    }

    /**
     * Variante por tabla e identificador para un escritor SIN modelo (ADR-004 §7). Solo la pueden usar los ficheros
     * declarados como escritores `explicita` de esa tabla en el mapa de cobertura (lo comprueba REQ-CORE-058).
     *
     * @param  array<array-key, mixed>  $changes
     * @param  array<array-key, mixed>  $context
     */
    public function recordExplicit(string $table, int $id, string $event, array $changes = [], array $context = []): void
    {
        $alias = $this->registry->aliasForTable($table)
            ?? throw new InvalidAuditData("La tabla «{$table}» no tiene alias en el registro de auditoría.");

        $this->write($this->prepare($this->context->connectionName(), $alias, $event, AuditChanges::explicit(null, $changes), $context), $id);
    }

    /**
     * Comprueba que se puede auditar en la transacción del cambio (ADR-004 §4).
     *
     * @throws AuditUnavailable
     */
    public function assertWritable(?string $connection): void
    {
        if (! $this->context->hasContext()) {
            throw AuditUnavailable::noContext();
        }
        if ($connection === null || $connection !== $this->context->connectionName()) {
            throw AuditUnavailable::foreignConnection((string) $connection);
        }
        // Una retrollamada `afterCommit` ve el contexto en memoria, pero ya no tiene transacción.
        if (DB::connection($connection)->transactionLevel() < 1) {
            throw AuditUnavailable::noTransaction();
        }
    }

    /**
     * Todo lo que puede fallar en PHP, ANTES de la sentencia de negocio (ADR-004 §4): comprobaciones, registro de eventos,
     * `context`, actor, instante y codificación JSON.
     *
     * @param  array<string, array<string, mixed>>  $changes
     * @param  array<array-key, mixed>  $context
     */
    public function prepare(?string $connection, string $type, string $event, array $changes, array $context = []): AuditEntry
    {
        $this->assertWritable($connection);

        return new AuditEntry(
            connection: (string) $connection,
            organizationId: $this->context->organizationId(),
            occurredAt: $this->clock->now()->format('Y-m-d H:i:s.uP'),
            actorUserId: $this->execution->actorUserId(),
            event: $event,
            type: $type,
            changes: $changes === [] ? null : self::encode($changes),
            context: self::encode($this->contextFor($event, $context)),
            requestId: $this->execution->requestId(),
        );
    }

    /** Inserta la fila preparada. Es el único paso posterior a la sentencia de negocio. */
    public function write(AuditEntry $entry, ?int $id): void
    {
        try {
            DB::connection($entry->connection)->table('audit_logs')->insert([
                'organization_id' => $entry->organizationId,
                'occurred_at' => $entry->occurredAt,
                'actor_type' => $entry->actorUserId === null ? 'sistema' : 'usuario',
                'actor_user_id' => $entry->actorUserId,
                'event' => $entry->event,
                'auditable_type' => $entry->type,
                'auditable_id' => $id,
                'changes' => $entry->changes,
                'context' => $entry->context,
                'request_id' => $entry->requestId,
            ]);
        } catch (QueryException $e) {
            // Sin mensaje ni valores: solo la clase y el SQLSTATE.
            Log::error(self::FAILED_CATEGORY, ['event.category' => self::FAILED_CATEGORY, 'exception' => $e::class, 'sqlstate' => (string) $e->getCode()]);

            throw $e;
        }
    }

    /**
     * Valores actuales de la fila de un modelo, para las columnas que la instancia no tiene cargadas (el «antes» de una
     * columna que quedó con su valor por defecto, o de un modelo leído con columnas parciales).
     *
     * @param  list<string>  $columns
     * @return array<string, mixed>
     */
    public function storedValues(Model $model, array $columns): array
    {
        $row = DB::connection($model->getConnection()->getName())->table($model->getTable())
            ->where($model->getKeyName(), $model->getRawOriginal($model->getKeyName()) ?? $model->getKey())
            ->where(OrganizationScope::COLUMN, $this->context->organizationId())
            ->first($columns);

        return $row === null ? [] : (array) $row;
    }

    private function savedKey(Model $model): int
    {
        $id = $model->getKey();
        if (! $model->exists || ! is_int($id)) {
            throw new InvalidAuditData('Solo se registra un evento sobre un modelo guardado.');
        }

        return $id;
    }

    private function assertSameOrganization(Model $model, AuditEntry $entry): void
    {
        $organizationId = $model->getRawOriginal(OrganizationScope::COLUMN);
        if ($organizationId !== null && (int) $organizationId !== $entry->organizationId) {
            throw ForeignOrganizationRecord::onUpdate();
        }
    }

    /**
     * `context` con lista cerrada por evento (DEC-97). `origin` y `command` los pone el sistema, nunca el llamante.
     *
     * @param  array<array-key, mixed>  $context
     * @return array<string, int|bool|string>
     */
    private function contextFor(string $event, array $context): array
    {
        $keys = $this->registry->contextKeys($event)
            ?? throw new InvalidAuditData("Evento fuera del registro de auditoría: «{$event}».");

        $result = ['origin' => $this->execution->origin()];
        $command = $this->execution->command();
        if (AuditChanges::isCode($command)) {
            $result['command'] = (string) $command;
        }

        foreach ($context as $key => $value) {
            $valid = match ($keys[$key] ?? null) {
                'code' => AuditChanges::isCode($value),
                'int' => is_int($value),
                'bool' => is_bool($value),
                'ulid' => is_string($value) && preg_match(AuditExecution::REQUEST_ID_PATTERN, $value) === 1,
                default => false,
            };
            if (! $valid) {
                throw new InvalidAuditData("Clave de context no admitida o con un valor no admitido en el evento «{$event}»: «{$key}».");
            }
            $result[(string) $key] = $value;
        }

        return $result;
    }

    /** @param  array<string, mixed>  $value */
    private static function encode(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
