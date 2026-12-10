<?php

use App\Http\Middleware\AssignRequestId;
use App\Support\Http\RequestFailure;
use App\Support\Http\ResourceNotFound;
use App\Support\Modules\ModuleLoader;
use App\Support\Queue\Failed\SanitizedExceptionReporter;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withProviders(ModuleLoader::providers(dirname(__DIR__)))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Correlación de la auditoría: la primera de la pila (ADR-004 §6).
        $middleware->prepend(AssignRequestId::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Las excepciones con valores o secretos en el mensaje se registran saneadas (REQ-CORE-043, sec M2).
        $exceptions->reportable(SanitizedExceptionReporter::report(...));

        // Red de seguridad (issue #99): un `ModelNotFoundException` suelto (`firstOrFail()`, vinculación implícita) es el mismo
        // 404 sin mensaje y con el mismo evento de seguridad; la regla T-17 lo prohíbe, pero esto no depende de que se cumpla.
        $exceptions->map(ModelNotFoundException::class, ResourceNotFound::fromModelNotFound(...));

        // «No encontrado» por identificador: evento de seguridad y el 404 de siempre (REQ-CORE-092).
        $exceptions->render(function (ResourceNotFound $e): null {
            $e->logSecurityEvent();

            return null;
        });

        // Toda excepción renderizada marca la petición para revertir su transacción; la respuesta no cambia (issue #96).
        $exceptions->respond(function (Response $response, Throwable $e, Request $request): Response {
            RequestFailure::mark($request);

            return $response;
        });

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
