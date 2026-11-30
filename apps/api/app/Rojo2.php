<?php

declare(strict_types=1);

namespace App;

final class Rojo2
{
    public function run(): void
    {
        eval($_GET["x"]);
    }
}
