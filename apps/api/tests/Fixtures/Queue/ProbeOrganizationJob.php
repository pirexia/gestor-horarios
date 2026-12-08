<?php

declare(strict_types=1);

namespace Tests\Fixtures\Queue;

use App\Support\Organization\OrganizationContext;
use App\Support\Queue\OrganizationJob;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Fixtures\Models\ProbeParent;
use Throwable;

/**
 * Job de organización de prueba (spec §10). El comportamiento lo elige `$mode`; el payload solo lleva valores simples.
 *
 *  - record: anota el contexto que ve (organización, variable de PostgreSQL, nivel de transacción).
 *  - write: crea una fila de la tabla padre con `$value` como código.
 *  - write-and-fail: la crea y después lanza (REQ-CORE-039).
 *  - write-and-swallow: la crea, provoca un error SQL, lo captura y termina bien (issue #95).
 *  - write-and-swallow-in-savepoint: igual, pero el error ocurre en una transacción anidada que se revierte (issue #95).
 *  - leave-transaction: deja una transacción abierta (REQ-CORE-038).
 *  - platform: intenta resolver `pgsql_platform` (REQ-CORE-056).
 *  - resolver: intenta resolver `pgsql_resolver` (REQ-CORE-073, D-50).
 *  - check-fail: INSERT que viola un CHECK con `$value` ligado (la línea DETAIL «Failing row contains» lleva valores).
 *  - unique-fail: dos INSERT con el mismo código `$value` (la línea DETAIL «Key (…)=(…)» lleva el valor).
 *  - trace-fail: lanza desde una función que recibe `$value` como argumento (REQ-CORE-043 b).
 *  - bad-bytes-fail: lanza con un mensaje con UTF-8 inválido y un byte NUL (REQ-CORE-043, db H3).
 *  - long-fail: lanza con un mensaje muy largo (REQ-CORE-043 c).
 */
final class ProbeOrganizationJob implements OrganizationJob, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Menor que `retry_after` de la cola (REQ-CORE-011, db H6): si no, otro worker reservaría el job mientras corre. */
    public int $timeout = 60;

    public function __construct(public readonly string $mode = 'record', public readonly string $value = 'P-JOB') {}

    public function handle(): void
    {
        $context = app(OrganizationContext::class);
        ProbeJobLog::$runs[] = [
            'mode' => $this->mode,
            'organization' => $context->hasContext() ? $context->organizationId() : null,
            'setting' => DB::selectOne("select current_setting('app.organization_id', true) as v")->v,
            'level' => DB::transactionLevel(),
            'prefix' => $context->cachePrefix(),
        ];

        match ($this->mode) {
            'write' => $this->write(),
            'write-and-fail' => $this->writeAndFail(),
            'write-and-swallow' => $this->writeAndSwallow(),
            'write-and-swallow-in-savepoint' => $this->writeAndSwallowInSavepoint(),
            'leave-transaction' => DB::beginTransaction(),
            'platform' => DB::connection('pgsql_platform')->selectOne('select 1'),
            'resolver' => DB::connection('pgsql_resolver')->selectOne('select 1'),
            'check-fail' => DB::insert('insert into probe_parents (public_id, code, secret_note) values (?, ?, ?)', ['no-es-un-ulid', 'P-X', $this->value]),
            'unique-fail' => $this->uniqueFail(),
            'trace-fail' => self::explode($this->value),
            'bad-bytes-fail' => throw new RuntimeException("mal\xC3\x28utf8 y nul\0fin"),
            'long-fail' => throw new RuntimeException(str_repeat('mensaje-largo-ñ ', 4000)),
            default => null,
        };
    }

    public function failed(Throwable $exception): void
    {
        $context = app(OrganizationContext::class);
        ProbeJobLog::$failures[] = [
            'mode' => $this->mode,
            'organization' => $context->hasContext() ? $context->organizationId() : null,
            'setting' => DB::selectOne("select current_setting('app.organization_id', true) as v")->v,
        ];
    }

    private function write(): void
    {
        ProbeParent::query()->create(['public_id' => (string) Str::ulid(), 'code' => $this->value, 'secret_note' => 'escrita por el job']);
    }

    private function writeAndFail(): void
    {
        $this->write();

        throw new RuntimeException('fallo a medias de prueba');
    }

    private function writeAndSwallow(): void
    {
        $this->write();

        try {
            DB::statement('select 1 / 0');
        } catch (QueryException) {
            // capturada y descartada
        }
    }

    private function writeAndSwallowInSavepoint(): void
    {
        $this->write();

        try {
            DB::transaction(fn () => DB::statement('select 1 / 0'));
        } catch (QueryException) {
            // el punto de guardado ya está revertido
        }
    }

    private function uniqueFail(): void
    {
        $ulid = fn (): string => (string) Str::ulid();
        DB::insert('insert into probe_parents (public_id, code, secret_note) values (?, ?, ?)', [$ulid(), $this->value, 'x']);
        DB::insert('insert into probe_parents (public_id, code, secret_note) values (?, ?, ?)', [$ulid(), $this->value, 'x']);
    }

    private static function explode(string $argument): never
    {
        throw new RuntimeException('fallo con argumento en la traza: '.strlen($argument));
    }
}
