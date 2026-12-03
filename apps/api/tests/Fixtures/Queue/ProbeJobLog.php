<?php

declare(strict_types=1);

namespace Tests\Fixtures\Queue;

/** Registro en memoria de lo que observan los trabajos de prueba (el worker corre en el proceso del test). Solo tests. */
final class ProbeJobLog
{
    /** @var list<array<string, mixed>> */
    public static array $runs = [];

    /** @var list<array<string, mixed>> */
    public static array $failures = [];

    /** @var list<array<string, mixed>> */
    public static array $platform = [];

    public static function reset(): void
    {
        self::$runs = [];
        self::$failures = [];
        self::$platform = [];
    }
}
