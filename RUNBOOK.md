# RUNBOOK — Operación

> Estado: versión mínima del paso 0.8, solo para las particiones de auditoría. El resto del runbook llega en el paso 0.11. Entorno y roles de base de datos: [`SYSADMIN.md`](SYSADMIN.md).

## 1. Partición anual de `audit_logs`

`audit_logs` tiene una partición por año (límites en UTC), creada por migración, y ninguna `DEFAULT`. Hoy existen 2026, 2027 y 2028. Nada las crea automáticamente (DEC-80).

### 1.1 Comprobación en la última entrega del año

Toda versión publicada antes de fin de año debe llevar la partición del año siguiente. En la última entrega del año, comprueba que existe (en local; el acceso en servidores llega con los pasos 0.12 y 0.13):

```bash
podman exec horarios-postgres psql -U horarios -d horarios -c "select c.relname, pg_get_expr(c.relpartbound, c.oid) from pg_inherits i join pg_class c on c.oid = i.inhrelid where i.inhparent = to_regclass('audit_logs') order by 1"
```

El CI falla si las migraciones no crean las particiones del año en curso y del siguiente (REQ-CORE-079). Ese test mira el repositorio, no la base desplegada: en producción solo cubre el riesgo esta comprobación.

### 1.2 Cómo añadirla

Con una **migración nueva**, una por año. No se modifica una migración ya publicada.

1. Copia `apps/api/database/migrations/2026_12_08_000015_create_audit_logs_2028_partition.php` con fecha de nombre nueva y cambia el año: `OrganizationSchema::partition('audit_logs', 'audit_logs_AAAA', 'AAAA-01-01 00:00:00+00', '<AAAA+1>-01-01 00:00:00+00')` en `up()` y `OrganizationSchema::dropIfWithoutStorage('audit_logs_AAAA')` en `down()`.
2. Añade la partición a las listas cerradas de los tests: `tests/Feature/Core/PrivilegesTest.php` y `AL_PARTITIONS` y `AL_DOWN_PARTITIONS` en `tests/Feature/Core/Schema/AuditLogsTest.php`. En ese mismo fichero, adelanta un año la fecha «fuera de rango» del test de REQ-CORE-079 (si no, falla) y actualiza los textos «Hoy existen 2026, 2027 y 2028» de este documento y de `SYSADMIN.md`.
3. Aplica la migración como `horarios_owner` (en local: `podman compose --profile tools run --no-deps --rm tools php artisan migrate --database=pgsql_owner`).

### 1.3 Si falta una partición

**Síntoma**: las inserciones en `audit_logs` fallan con SQLSTATE 23514 (`no partition of relation "audit_logs" found for row`) y fallan con ellas las operaciones auditadas, a partir del 1 de enero (UTC) del año sin partición.

**Actuación**: añadir la partición de ese año (§1.2), desplegar y aplicar la migración, y repetir las operaciones que fallaron.

## 2. Reversión de una versión

En producción **se revierte el código, no las migraciones de auditoría**: el esquema es compatible con la versión anterior.

El `down()` de las migraciones `2026_12_08_000012` a `000015` se niega a borrar una partición (o la tabla) con datos almacenados. En desarrollo, una reversión de varias migraciones que se detenga ahí deja borradas las particiones vacías ya revertidas: se recuperan volviendo a ejecutar `migrate`.
