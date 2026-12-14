---
name: modulo-nuevo
description: Estructura y pasos para crear un módulo (bounded context) nuevo en la API o en el frontend. Úsala al iniciar cualquier módulo del §6 del plan (CORE, AUTH, PERM, ORG, CAL, SCHED, TELE, ABS, ONCALL, NOTIF, ICS, REP, PRIV…) que no exista todavía.
---

# Crear un módulo nuevo

Monolito modular con el patrón estandarizado en plataforma-educativa: cada módulo es un *bounded context* en `apps/api/app/Modules/<Modulo>/`, **activable por organización** (§6 del plan) y vigilado por tests de arquitectura (Pest `arch()`). No hay plugins dinámicos (§3 del plan).

> El generador `php artisan make:module` y los tests de arquitectura existen desde el paso 0.10 (spec `docs/specs/0.10-generador-modulos.md`; REQ-CORE-900 a 914). El generador crea la parte de API; **la parte web y la documentación no las genera** (el esqueleto web es del 1.7).

## Generador: lo que hace y lo que no

Se ejecuta en el contenedor `tools` (`podman compose --profile tools run --no-deps --rm tools php artisan make:module …`), solo con `APP_ENV` `local` o `testing`.

`make:module <CÓDIGO> --name="<nombre es-ES>" --phase=<n> [--depends-on=<CÓDIGO>,…] [--essential] [--entity=<Nombre> --table=<tabla> --alias=<alias>] [--timestamp=<AAAA_MM_DD_HHMMSS>] [--dry-run]`

- El código es `^[A-Z]{2,8}$`; de él salen el directorio y el espacio de nombres (`ONCALL` → `Oncall`), el fichero de idioma, el prefijo de claves y de permisos (`oncall`).
- Valida todo **antes** de escribir y **nunca sobrescribe**; con `--dry-run` lista lo que crearía. Si existe `bootstrap/cache/modules.php`, avisa de que hace falta `modules:clear`.
- Opciones de destino `--path`, `--namespace`, `--lang-path` y `--tests-path`: **solo para el *fixture* dorado**. O son todas las de por defecto o todas están bajo `tests/Fixtures/`; un módulo real no las usa.
- Genera: proveedor autodescubrible, descriptor (con `declaredPermissions()` vacío), `Http/routes.php` sin rutas, un fichero de idioma por cada idioma de `config/locales.php` y el test de registro e idioma. Con `--entity`, además: migración con RLS (`OrganizationSchema`), modelo auditable con su alias y cobertura, y su test de aislamiento (`tests/Feature/<Modulo>/`).
- **No genera**: permisos, rutas ni OpenAPI; `UPDATE` por columna, `DELETE` ni `deleted_at`; la política de auditoría de cada columna nueva; plantillas de rol; traducciones en y pt-PT (quedan con el texto es-ES para `traductor`); `docs/modulos/<MOD>/` (se copia a mano de `_PLANTILLA`); nada en `apps/web`.
- **Fixture dorado `ZFIX`** (`tests/Fixtures/Modules/Zfix`): lo generó el propio comando y un test lo regenera y exige que salga **idéntico byte a byte**. Si cambias un *stub*, regenera el dorado y revisa su diff en el PR.
- **Reglas de estructura y frontera** (`tests/Feature/Core/Architecture/`): frontera entre módulos, propiedad de tablas, rutas con permiso y estructura de módulo. Las excepciones son listas cerradas (la de frontera, vacía; la de rutas públicas, solo `GET api/health`).
- **Aliases provisionales**: `permission:` y `module-enabled:` **deniegan siempre (403)** hasta el 1.5 y el 1.1; ver `permisos-y-roles`.
- **R-03**: el plan sitúa el generador en el 0.10 (no «en los pasos 0.4 y 0.8»); la discrepancia queda resuelta.

## Estructura en la API

```
apps/api/app/Modules/<Modulo>/
├── Domain/          entidades, objetos de valor, eventos, interfaces públicas; Domain/Models/ = modelos Eloquent
├── Application/     casos de uso, DTOs
├── Infrastructure/  <Modulo>ServiceProvider.php, repositorios, adaptadores, listeners, jobs, comandos
├── Http/            controladores, requests, resources y routes.php
└── Database/migrations/
```

Una capa no se crea hasta que tiene contenido (sin `--entity` no hay `Domain/` ni `Database/`). Los tests viven en `apps/api/tests/Feature/<Modulo>/`.

## Piezas obligatorias

| Pieza | Qué la vigilará |
|-------|-----------------|
| `Infrastructure/<Modulo>ServiceProvider.php`, autodescubierto, con `loadMigrationsFrom` | Test de arquitectura |
| Descriptor del módulo: `code`, `name_key`, `phase`, `depends_on`, `essential` | Test de arquitectura |
| `declaredPermissions()` con `applicable_scopes` (`organizacion`, `branch`, `equipo`, `propio`) por permiso | Test de arquitectura |
| `Http/routes.php` con middleware `permission:` en todo endpoint y `module-enabled:<código>` antes si el módulo no es esencial | Test de arquitectura |
| Ficheros de idioma `lang/{es,en,pt_PT}/<código>.php` y el nombre del módulo en los tres idiomas | Test de paridad |
| Tablas con el ayudante de migración de organización: `organization_id`, RLS, `public_id` ULID, `text`, `timestampTz` | Test de arquitectura + `db-reviewer` |
| Modelos `extends OrganizationModel`, `implements Auditable` (con `RecordsAudit`) y **alias obligatorio** en el registro de auditoría (`config/audit.php › types`; desde el 1.1, el proveedor del módulo): el *morph map* estricto sale de ahí | Test de arquitectura |
| `auditValuePolicy()` sin valor por defecto: `oculto` para identificadores personales, texto libre y salud; `valor` para lo que alimenta nómina o un derecho laboral (skill `auditoria`) | REQ-CORE-084 |
| `sensitiveAttributes()` (salud, retribución): cada uno en `auditValuePolicy()` como `oculto` y con cast `encrypted`; se leen solo tras `recordRead()` | REQ-CORE-084 y 091 |
| Entrada de cada tabla en `config/audit.php › coverage` (`pendiente` → `modelo`/`explicita`/`plataforma` en la misma entrega) y test que cite `INV-003` y la tabla | REQ-CORE-058 |
| Escrituras sobre modelos auditables **por instancia**, nunca `query()->update()/delete()` masivo (no dispara la auditoría) | Test de arquitectura (`INV-003`) |
| Búsqueda por `public_id` solo con `PublicIdResolver`; sin `*OrFail`, `sole` ni parámetros de ruta tipados con un modelo (vinculación implícita vetada) | T-17 y REQ-CORE-092 |
| Documentación: `docs/modulos/<MOD>/{funcional,datos,api,permisos,operacion}.md` | `doc-reviewer` |

## Estructura en el frontend

```
apps/web/src/modules/<modulo>/
├── shell.ts          rutas, navegación y bloques del panel
├── api/index.ts      superficie pública
├── types/index.ts    superficie pública
├── locales/{es-ES,en,pt-PT}.json
└── views/ components/ composables/   internos
```

Se registra a mano en `src/navigation/modules.ts` y en `src/i18n/` (el generador no toca la web hasta el 1.7). Skill `frontend-spa`.

## Reglas de frontera (`INV-007`)

- Un módulo **no importa** clases internas de otro: solo su `Domain` público (todo `Domain` salvo `Domain\Models`; interfaces, eventos, enumerados), **nunca `Domain\Models`**. Tampoco usa `App\Http`, `App\Providers` ni `Tests\`, y `App\Support` no usa ningún módulo (REQ-CORE-908). La FK en base de datos se permite; la lectura va por interfaz.
- Comunicación por **eventos de dominio** (p. ej. `AbsenceApproved` de ABS lo consumen SCHED, para marcar los días, y ONCALL, para detectar el conflicto con una guardia) o por interfaces (p. ej. `HolidayResolver` de CAL, que SCHED y ONCALL consultan para clasificar un día).
- Se comprueban permisos, nunca roles.
- Prohibido consultar tablas de otro módulo.
- Si dos módulos necesitan compartir mucho, quizá son uno, o falta uno común: plantéalo antes de acoplarlos.
- Las listas de excepciones de los tests de arquitectura son cerradas y solo se amplían con aprobación del usuario.

## Checklist de alta

- [ ] Especificación aprobada en `docs/modulos/<MOD>/`
- [ ] Descriptor y entrada en el catálogo de módulos activables
- [ ] Dependencias declaradas (`depends_on`)
- [ ] Permisos con recurso, acciones y ámbitos
- [ ] Comportamiento con el módulo desactivado: oculto en la UI y respuesta informativa en la API
- [ ] Traducciones en es-ES, en y pt-PT
- [ ] Tests en `tests/Feature/<Modulo>/`, con aislamiento entre organizaciones y de ámbito en listado y detalle
- [ ] Tests de arquitectura en verde
- [ ] Revisores obligatorios según el módulo (skill `ahorro-de-cuota`, punto 3)
