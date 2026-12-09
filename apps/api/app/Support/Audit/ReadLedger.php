<?php

declare(strict_types=1);

namespace App\Support\Audit;

/** Testigos de lectura de UNA ejecución (ADR-004 §8; REQ-CORE-091): qué objetos tienen escrita su fila `read`. */
final class ReadLedger
{
    /** @var array<string, true> por «alias:id» */
    private array $tokens = [];

    private bool $performed = false;

    public function add(string $alias, int $id): void
    {
        $this->tokens["{$alias}:{$id}"] = true;
        $this->performed = true;
    }

    public function has(string $alias, int $id): bool
    {
        return isset($this->tokens["{$alias}:{$id}"]);
    }

    public function performed(): bool
    {
        return $this->performed;
    }

    public function forget(): void
    {
        $this->tokens = [];
    }
}
