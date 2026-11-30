<?php

declare(strict_types=1);

namespace App;

final class Rojo2
{
    public function run(): void
    {
        exec('ls '.$_GET['x']);
        unserialize($_GET['y']);
        $hash = md5($_GET['password']);
        eval('echo '.$_GET['z'].';');
        echo $hash;
    }
}
