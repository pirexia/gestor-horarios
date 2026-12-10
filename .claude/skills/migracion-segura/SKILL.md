---
name: migracion-segura
description: Cómo escribir migraciones de base de datos compatibles con despliegue sin interrupción. Úsala siempre que se cree o modifique una migración, o al revisar cambios de esquema.
---

# Migraciones sin interrupción

Durante un despliegue conviven la versión anterior y la nueva. El esquema debe funcionar con **ambas**.

## Patrón expand/contract

| Entrega | Acción |
|---------|--------|
| 1 · Expand | Añadir lo nuevo, opcional y con valor por defecto. Rellenar en segundo plano. |
| 2 · Migrate | Desplegar el código que escribe y lee en lo nuevo. Doble escritura si hace falta. |
| 3 · Contract | Cuando ninguna versión viva usa lo antiguo, eliminarlo. |

**Nunca** renombres o elimines una columna en la misma entrega en que el código deja de usarla.

## Prohibido

- Columna `NOT NULL` sin valor por defecto sobre una tabla con datos.
- Crear índices bloqueando la tabla: `CREATE INDEX CONCURRENTLY` (fuera de transacción).
- Cambiar el tipo de una columna con datos sin columna intermedia.
- Recorrer millones de filas dentro del despliegue: va a un job.
- Migraciones irreversibles sin aprobación explícita documentada.
- Ampliar o corregir un `CHECK` o un `EXCLUDE` con `ADD CONSTRAINT` a secas sobre una tabla con filas: bloquea la tabla mientras valida. Usa `NOT VALID` + `VALIDATE CONSTRAINT` (ver `references/check-not-valid.md`). Un `EXCLUDE` no admite `NOT VALID`: en tabla con datos, comprueba antes con una consulta que no hay solapes y hazlo en una ventana acordada.

## Obligatorio en toda tabla de negocio

- `organization_id` con índice compuesto que encabece las consultas frecuentes, y **política RLS** en la misma migración: se crea con `App\Support\Database\OrganizationSchema` (RLS forzada, `ON DELETE RESTRICT` e índice hijo en las FK compuestas). Una tabla sin `organization_id` solo si figura en `config/organizations.php` (`shared_tables`), y ampliarlo exige aprobación del usuario.
- Las migraciones corren con `horarios_owner`: `podman compose --profile tools run --no-deps --rm tools php artisan migrate --database=pgsql_owner`.
- `created_at`, `updated_at` y, donde la especificación lo pida, `deleted_at`, `created_by`, `updated_by`.
- Claves foráneas y restricciones en la base de datos.
- Tipos: instantes `TIMESTAMPTZ`; fechas civiles `date`; zona horaria IANA en `text`; importes en céntimos enteros; duraciones en minutos enteros (skill `tiempo-y-turnos`).
- `public_id` ULID en toda entidad expuesta.
- Tablas de alto crecimiento (asignaciones diarias de cuadrante, asignaciones de guardia, auditoría, notificaciones): índice por `(organization_id, fecha)` y particionado por año si el volumen lo justifica (3000 personas × 365 días ≈ 1,1 M filas/año solo de cuadrante).

- Particiones: solo con `OrganizationSchema::partition()`, que usa `ATTACH PARTITION` (`SHARE UPDATE EXCLUSIVE` en el padre; `CREATE TABLE … PARTITION OF` tomaría `ACCESS EXCLUSIVE` y detendría la tabla). Créalas **por adelantado** por migración (año en curso y siguiente): sin partición `DEFAULT`, una fila fuera de rango falla.

- Una migración o un relleno que **escribe datos de negocio de tablas auditables** no deja rastro por sí solo (DEC-120): las migraciones quedan fuera del mapa de cobertura y las vigila `db-reviewer`. Si el relleno cambia datos que importan a nómina, a un derecho laboral o a datos personales, déjalo en un job o comando que audite con `AuditRecorder`, o justifícalo en la propia migración.
- `partition()` copia a la partición nueva **todos los privilegios de tabla y los privilegios por columna** del padre, de cada rol (`pg_attribute.attacl`, no `information_schema`). `audit_logs` y sus particiones tienen `INSERT` por columna (sin `id` ni `created_at`): una partición creada fuera de `partition()` no los hereda y rompe REQ-CORE-057.

## Datos de referencia

Los catálogos sin `organization_id` (países, zonas horarias, festivos nacionales importados) se cargan con *seeders* idempotentes o jobs, nunca con `INSERT` dentro de la migración, salvo valores fijos del propio esquema (estados, tipos cerrados).

## Topes de sesión de los roles (`infra/postgres/init-roles.sh`)

`horarios_owner` (migraciones) trabaja con `lock_timeout` de 10 s: una migración que espera un bloqueo más de 10 s falla en lugar de bloquear la tabla; usa `CREATE INDEX CONCURRENTLY` y *backfills* troceados fuera de la transacción larga.
