<?php

use App\Support\Queue\Failed\ExceptionSanitizer;
use App\Support\Queue\Failed\SanitizingFailedJobProvider;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Monolog\Formatter\LineFormatter;
use Monolog\Handler\TestHandler;
use Symfony\Component\Mailer\Exception\TransportException;

// Paso 0.7 · Saneado de failed_jobs.exception: clientes externos, URL, UTF-8 y fallo del INSERT (REQ-CORE-043; sec M1, db H3).

it('REQ-CORE-043 · las excepciones de clientes HTTP y de correo conservan la clase y no el mensaje, que puede llevar URL firmadas o destinatarios', function (Throwable $exception) {
    $text = ExceptionSanitizer::sanitize($exception, 16384);

    expect($text)->not->toContain('SECRETO-DE-LA-URL')
        ->and($text)->not->toContain('persona@example.com')
        ->and($text)->toContain($exception::class);
})->with([
    fn () => new ConnectException('cURL error 28: https://api.example.com/v1/x?sig=SECRETO-DE-LA-URL persona@example.com', new Request('GET', 'https://api.example.com')),
    fn () => new ConnectionException('Timeout https://api.example.com/v1/x?sig=SECRETO-DE-LA-URL persona@example.com'),
    fn () => new TransportException('Fallo SMTP para persona@example.com en https://api.example.com/x?sig=SECRETO-DE-LA-URL'),
]);

it('REQ-CORE-043 · en cualquier otro mensaje las URL se recortan a [url] (con su ?sig=) y el resto del mensaje se conserva', function () {
    $text = ExceptionSanitizer::sanitize(new RuntimeException('no se pudo leer https://files.example.com/a/b?sig=SECRETO-DE-LA-URL&x=1 por timeout'), 16384);

    expect($text)->not->toContain('SECRETO-DE-LA-URL')
        ->and($text)->not->toContain('files.example.com')
        ->and($text)->toContain('RuntimeException: no se pudo leer [url] por timeout');
});

it('REQ-CORE-043 · el texto saneado es UTF-8 válido y sin NUL aunque el mensaje no lo sea (db H3)', function () {
    $text = ExceptionSanitizer::sanitize(new RuntimeException("mal\xC3\x28utf8 y nul\0fin"), 16384);

    expect(mb_check_encoding($text, 'UTF-8'))->toBeTrue()
        ->and(str_contains($text, "\0"))->toBeFalse()
        ->and(mb_check_encoding(ExceptionSanitizer::headline(new RuntimeException("x\xC3\x28\0")), 'UTF-8'))->toBeTrue();
});

/** @return array{0: SanitizingFailedJobProvider, 1: ArrayObject<int, array<string, mixed>>} proveedor cuyos INSERT quedan anotados; los `$failures` primeros lanzan */
function providerWithInsertFailures(int $failures): array
{
    $rows = new ArrayObject;
    $attempts = 0;
    $builder = Mockery::mock();
    $builder->shouldReceive('insert')->andReturnUsing(function (array $row) use (&$attempts, $failures, $rows): bool {
        if (++$attempts <= $failures) {
            throw new RuntimeException('INSERT rechazado');
        }
        $rows[] = $row;

        return true;
    });
    $connection = Mockery::mock();
    $connection->shouldReceive('table')->with('failed_jobs')->andReturn($builder);
    $resolver = Mockery::mock(ConnectionResolverInterface::class);
    $resolver->shouldReceive('connection')->with('pgsql')->andReturn($connection);

    return [new SanitizingFailedJobProvider($resolver, 'pgsql', 'failed_jobs', app('config')), $rows];
}

it('REQ-CORE-043 · si el INSERT con el texto saneado falla, el fallo se registra con un texto mínimo y no sube al worker (db H3)', function () {
    [$provider, $rows] = providerWithInsertFailures(1);

    $uuid = $provider->log('database', 'default', json_encode(['uuid' => 'u-1']), new RuntimeException('secreto'));

    expect($uuid)->toBe('u-1')
        ->and($rows)->toHaveCount(1)
        ->and($rows[0]['exception'])->toContain('RuntimeException (texto no registrable')
        ->and($rows[0]['exception'])->not->toContain('secreto');
});

it('REQ-CORE-043 · si tampoco cabe el texto mínimo, log() no lanza (se reporta) y devuelve el uuid', function () {
    [$provider, $rows] = providerWithInsertFailures(2);

    expect($provider->log('database', 'default', json_encode(['uuid' => 'u-2']), new RuntimeException('x')))->toBe('u-2')
        ->and($rows)->toHaveCount(0);
});

// --- Registro de la aplicación (sec M2) -----------------------------------------------------------------------------

/** Escribe `$exception` por el gestor de excepciones real en un canal de Monolog con TestHandler y devuelve lo escrito. */
function reportedRecords(Throwable $exception): string
{
    config(['logging.channels.probe' => ['driver' => 'monolog', 'handler' => TestHandler::class], 'logging.default' => 'probe']);
    app('log')->forgetChannel('probe');
    app(ExceptionHandler::class)->report($exception);

    /** @var TestHandler $handler */
    $handler = app('log')->channel('probe')->getLogger()->getHandlers()[0];
    $handler->setFormatter(new LineFormatter(null, null, true));
    $text = '';
    foreach ($handler->getRecords() as $record) {
        $text .= $record->message.' '.json_encode($record->context).' '.(string) $record->formatted."\n";
        foreach ($record->context as $value) {
            $text .= $value instanceof Throwable ? $value->getMessage().' '.$value->getTraceAsString() : '';
        }
    }

    return $text;
}

it('REQ-CORE-043 · una QueryException con el centinela no lo deja en el registro de la aplicación, y la clase y el SQL sin valores sí (sec M2)', function () {
    $pdo = new PDOException('DETAIL: Key (code)=(CENTINELA-LOG) already exists.');
    $query = new QueryException('pgsql', 'insert into t (c) values (?)', ['CENTINELA-LOG'], $pdo);

    $log = reportedRecords(new RuntimeException('envoltorio', 0, $query));

    expect($log)->not->toContain('CENTINELA-LOG')
        ->and($log)->toContain('QueryException')
        ->and($log)->toContain('insert into t (c) values (?)');
});

it('REQ-CORE-043 · una excepción no sensible sigue su registro normal, con su mensaje (sec M2)', function () {
    expect(reportedRecords(new RuntimeException('mensaje-normal-sin-secretos')))->toContain('mensaje-normal-sin-secretos');
});
