---
name: modulo-nuevo
description: Estructura y pasos para crear un módulo (bounded context) nuevo en la API o en el frontend. Úsala al iniciar cualquier módulo del §6 del plan (CORE, AUTH, PERM, ORG, CAL, SCHED, TELE, ABS, ONCALL, NOTIF, ICS, REP, PRIV…) que no exista todavía.
---

# Crear un módulo nuevo

Monolito modular con el patrón estandarizado en plataforma-educativa: cada módulo es un *bounded context* en `apps/api/app/Modules/<Modulo>/`, **activable por organización** (§6 del plan) y vigilado por tests de arquitectura (Pest `arch()`). No hay plugins dinámicos (§3 del plan).

> El generador `php artisan make:module` y los tests de arquitectura se construyen en la fase 0 (pasos 0.4 y 0.8) y la fase 1. Hasta que existan, esta skill es el contrato; después, el generador lo aplica solo y esta skill describe lo que no genera.

## Estructura en la API

```
apps/api/app/Modules/<Modulo>/
├── Domain/          entidades, objetos de valor, eventos, interfaces públicas; Domain/Models/ = modelos Eloquent
├── Application/     casos de uso, DTOs
├── Infrastructure/  <Modulo>ServiceProvider.php, repositorios, adaptadores, listeners, jobs, comandos
├── Http/            controladores, requests, resources y routes.php
└── Database/migrations/
```

Una capa no se crea hasta que tiene contenido. Los tests viven en `apps/api/tests/Feature/<Modulo>/`.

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

Se registra a mano en `src/navigation/modules.ts` y en `src/i18n/`. Skill `frontend-spa`.

## Reglas de frontera (`INV-007`)

- Un módulo **no importa** clases internas de otro: solo su `Domain` público (interfaces, eventos, enumerados), **nunca `Domain\Models`**. La FK en base de datos se permite; la lectura va por interfaz.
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
