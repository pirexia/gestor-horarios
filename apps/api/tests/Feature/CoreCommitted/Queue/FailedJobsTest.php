<?php

use App\Support\Queue\Failed\ExceptionSanitizer;
use App\Support\Queue\Failed\SanitizingFailedJobProvider;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\QueryException;
use Tests\Fixtures\Queue\ProbeOrganizationJob;
use Tests\Support\ProbeData;

// Paso 0.7 · Saneado de failed_jobs.exception (ADR-002 §7.6, DEC-38). Spec §11.6 y §11.10.
//
// El worker real inserta en failed_jobs con horarios_app (solo INSERT); la lectura de la prueba va con plataforma.

const FJ_A = ProbeData::ORG_A;

/** Encola un job de organización de prueba en A, lo procesa hasta fallar y devuelve el texto guardado en failed_jobs.exception. */
function failAndReadException(object $test, string $mode, string $value): string
{
    inOrganization(FJ_A, fn () => app(Dispatcher::class)->dispatch(new ProbeOrganizationJob($mode, $value)));
    $test->runWorker();

    $failed = $test->failedJobs();
    expect($failed)->toHaveCount(1);

    return $failed[0]->exception;
}

it('REQ-CORE-043 · el registro de fallos de la aplicación es el que sanea', function () {
    expect(app('queue.failer'))->toBeInstanceOf(SanitizingFailedJobProvider::class)
        ->and(config('organizations.queue.failed_exception_max_bytes'))->toBe(16384);
});

it('REQ-CORE-043 · una QueryException con el centinela ligado no lo deja en failed_jobs.exception y conserva la clase, el SQLSTATE y el SQL sin valores', function () {
    $exception = failAndReadException($this, 'check-fail', ProbeData::SENTINEL_A);

    expect($exception)->not->toContain(ProbeData::SENTINEL_A)
        ->and($exception)->toContain('Illuminate\Database\QueryException')
        ->and($exception)->toContain('SQLSTATE[23514]')
        ->and($exception)->toContain('insert into probe_parents (public_id, code, secret_note) values (?, ?, ?)')
        ->and(strlen($exception))->toBeLessThanOrEqual(16384);
});

it('REQ-CORE-043 · una violación de unicidad cuyo DETAIL de PostgreSQL contiene el centinela: la exception guardada tampoco (precisión DEC-38 a)', function () {
    $exception = failAndReadException($this, 'unique-fail', ProbeData::SENTINEL_A);

    expect($exception)->not->toContain(ProbeData::SENTINEL_A)
        ->and($exception)->not->toContain('already exists')            // el mensaje del controlador (con su DETAIL) se descarta
        ->and($exception)->toContain('UniqueConstraintViolationException')
        ->and($exception)->toContain('SQLSTATE[23505]')
        ->and($exception)->toContain('PDOException');                  // la previa también se conserva sin mensaje
});

it('REQ-CORE-043 · un fallo cuya traza lleva el centinela como argumento: la exception guardada no lo contiene (precisión DEC-38 b)', function () {
    $previous = ini_set('zend.exception_ignore_args', '0');   // el valor por defecto sin php.ini de producción: la traza lleva argumentos

    try {
        $short = 'CENT-ARG-A';   // la traza de PHP trunca los argumentos de texto a 15 caracteres: el centinela corto sí cabe entero
        $exception = failAndReadException($this, 'trace-fail', $short);
    } finally {
        ini_set('zend.exception_ignore_args', (string) $previous);
    }

    expect($exception)->not->toContain($short)
        ->and($exception)->toContain('RuntimeException: fallo con argumento en la traza')   // la clase y el mensaje se conservan
        ->and($exception)->toContain('ProbeOrganizationJob->handle()');                      // y también los marcos de la traza
});

it('REQ-CORE-043 · la exception guardada no supera la longitud máxima configurada, con corte seguro para UTF-8 y marca de truncado (precisión DEC-38 c)', function () {
    $default = failAndReadException($this, 'long-fail', 'x');

    expect(strlen($default))->toBeLessThanOrEqual(16384)->and($default)->toEndWith(ExceptionSanitizer::TRUNCATED);

    $this->truncateQueueTables();
    config(['organizations.queue.failed_exception_max_bytes' => 1001]);   // impar: el corte cae en mitad de una «ñ» de 2 bytes
    $short = failAndReadException($this, 'long-fail', 'x');

    expect(strlen($short))->toBeLessThanOrEqual(1001)
        ->and(mb_check_encoding($short, 'UTF-8'))->toBeTrue()
        ->and($short)->toEndWith(ExceptionSanitizer::TRUNCATED);
});

it('REQ-CORE-043 · el saneador descarta el mensaje de toda la cadena de excepciones previas de base de datos', function () {
    $secret = 'VALOR-SECRETO-SINTETICO';
    $pdo = new PDOException("DETAIL: Key (code)=({$secret}) already exists.");
    $query = new QueryException('pgsql', 'insert into t (c) values (?)', [$secret], $pdo);
    $outer = new RuntimeException('envoltorio sin datos', 0, $query);

    $text = ExceptionSanitizer::sanitize($outer, 16384);

    expect($text)->not->toContain($secret)
        ->and($text)->toContain('RuntimeException: envoltorio sin datos')
        ->and($text)->toContain('insert into t (c) values (?)');
});

it('REQ-CORE-043 · un fallo con UTF-8 inválido y un byte NUL en el mensaje se registra completo, no con el texto de reserva (db H3)', function () {
    $exception = failAndReadException($this, 'bad-bytes-fail', 'x');

    expect($exception)->toContain('RuntimeException: mal')
        ->and($exception)->not->toContain('texto no registrable')
        ->and(mb_check_encoding($exception, 'UTF-8'))->toBeTrue();
});
