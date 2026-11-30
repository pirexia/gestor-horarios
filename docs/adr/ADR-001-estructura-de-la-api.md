# ADR-001 · Estructura de la API: OpenAPI a mano, imagen multietapa y autodescubrimiento de módulos

- **Estado**: ACEPTADA (2026-11-30, decididas una a una con el usuario en el paso 0.4)
- **Paso**: 0.4 · Esqueleto de la API
- **Sigue el patrón de**: PE ADR-037 (imagen multietapa) y el contrato OpenAPI a mano de plataforma-educativa

## Contexto

El paso 0.4 crea `apps/api` (Laravel 13, PHP 8.4). Hay que fijar tres cosas que condicionan todos los módulos posteriores: cómo se mantiene el contrato OpenAPI, cómo se construye la imagen y cómo se descubren los módulos.

## Decisiones

### 1. OpenAPI escrito a mano, partido por ficheros

- `apps/api/openapi.yaml` (info, servidores y una entrada por ruta) y `apps/api/openapi/paths/*.yaml` (una operación por fichero, referenciada con `$ref`).
- `OpenApiTest` cruza las rutas registradas bajo `/api` con la especificación en los dos sentidos: una ruta sin documentar o una documentada que no existe hace fallar el test.
- No se añade ninguna dependencia.

**Motivo**: el contrato se revisa en el PR y va antes que el código. Con ~30 módulos previstos, un contrato explícito vale más que el ahorro de escribirlo. Está probado en PE.

### 2. Un solo `Containerfile` multietapa

`infra/containers/api/Containerfile`, con contexto `apps/api`:

| Etapa | Contenido |
|-------|-----------|
| `base` | FrankenPHP 1 sobre PHP 8.4 y las extensiones (`pdo_pgsql`, `pgsql`, `zip`, `intl`, `mbstring`, `redis`, `opcache`, `pcntl`) |
| `dev` | `base` + Composer; el código llega por bind mount |
| `build` | `composer install --no-dev --optimize-autoloader` |
| `prod` | FrankenPHP en modo clásico, sin Composer, usuario `www-data` |

`api` y `worker` comparten imagen con distinto comando (`queue:work`, driver `database`, D-28).

**Motivo**: una sola definición de extensiones y de versión de PHP, de modo que desarrollo y producción no divergen en eso. La paridad **no** alcanza al servidor HTTP: `dev` arranca con `php artisan serve` y `prod` con `frankenphp php-server` (modo clásico); el comportamiento HTTP de producción se comprueba con la imagen `prod` y en el E2E real.

### 3. Autodescubrimiento de módulos

- `App\Support\Modules\ModuleLoader` busca `app/Modules/*/Infrastructure/*ServiceProvider.php` y registra solo las clases que existen y extienden `ServiceProvider`. `bootstrap/app.php` los pasa a `withProviders()`.
- En producción, `php artisan optimize` ejecuta `modules:cache` (fichero `bootstrap/cache/modules.php`, ignorado por Git) y `optimize:clear` ejecuta `modules:clear`.
- `GET /api/health` vive en `app/Http` (plataforma, no un módulo): sin organización ni permisos, público a propósito (excepción explícita a INV-002) y con respuesta mínima. El detalle del fallo va solo a los registros (D-34).
- El autodescubrimiento se prueba con módulos de prueba en `tests/Fixtures/Modules`. `app/Modules/` queda con un `.gitkeep` hasta el primer módulo real (paso 1.1); `ModuleLoader` lo tolera y hay test.

**Motivo**: no se crea un `CORE` a medias que haya que rehacer en el 1.1, cuando se decidan su descriptor, permisos y *morph map*.

## Consecuencias

- Toda ruta nueva exige su entrada en OpenAPI en la misma entrega.
- Un módulo se añade sin tocar `bootstrap`, pero hay que desplegar con `optimize` para que la caché sea coherente; sin él, el descubrimiento se repite en cada petición (funciona, pero más lento). Ejecutar `optimize` en la imagen o en el arranque de `prod` queda para los pasos 0.12 y 0.13.
- `OpenApiTest` usa `symfony/yaml`, que se declara en `require-dev` (ya llegaba como dependencia de Laravel; no añade peso).
- El generador `make:module` y los tests de arquitectura (paso 0.10) se apoyan en esta convención de rutas.

## Alternativas descartadas

- **Scramble** (`dedoc/scramble`) o **swagger-php** para generar OpenAPI: dependencia nueva y una especificación que describe lo que el código hace, no lo que debe hacer.
- **`Containerfile` y `Containerfile.dev` separados**: las extensiones se duplican y pueden divergir. **`php:8.4-cli` en desarrollo**: se probaría en un runtime distinto del de producción.
- **Módulo `Core` ya en el 0.4** y **lista explícita en `config/modules.php`**: lo primero adelanta decisiones del 1.1; lo segundo no es autodescubrimiento.
