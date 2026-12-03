<?php

declare(strict_types=1);

namespace Tests\Fixtures\Queue;

use App\Support\Organization\OrganizationContext;
use App\Support\Queue\PlatformJob;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;

/** Job de plataforma de prueba (lista cerrada `organizations.platform_jobs`, que añade el TestCase): corre sin contexto. */
final class ProbePlatformJob implements PlatformJob, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function handle(): void
    {
        $platform = DB::connection('pgsql_platform');
        ProbeJobLog::$platform[] = [
            'hasContext' => app(OrganizationContext::class)->hasContext(),
            'user' => $platform->selectOne('select current_user as u')->u,
            'setting' => $platform->selectOne("select current_setting('app.organization_id', true) as v")->v,
        ];
    }
}
