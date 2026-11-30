---
name: postgres-rendimiento
description: Diseño de esquema, índices, rangos, particionado y rendimiento en PostgreSQL para este proyecto. Úsala al crear o revisar migraciones, al escribir consultas de cuadrantes, guardias, listados o informes, y ante cualquier lentitud de base de datos.
---

# PostgreSQL: esquema y rendimiento

Complementa a `migracion-segura` (despliegue sin corte) y a `tiempo-y-turnos` (tipos de tiempo).

## Volumen de referencia (D-24)

500-3000 personas. Un cuadrante diario de 3000 personas genera ~1,1 M filas/año; las guardias, muchas menos pero con rangos. Las vistas típicas: semana o mes de un equipo (decenas de personas × 7-31 días) y validación de un periodo para todo un branch.

## El orden de las columnas del índice no es opcional

Toda consulta filtra por `organization_id`: va **primero**. Y casi todas filtran por periodo:

```sql
-- Cuadrante de un equipo en un mes
CREATE INDEX ON schedule_days (organization_id, team_id, day);
-- Cuadrante de una persona
CREATE INDEX ON schedule_days (organization_id, person_id, day);
```

Antes de crear un índice, escribe la consulta que lo usa. Si no puedes, no lo crees.

## Rangos y solapes

- Turnos de guardia y asignaciones como `tstzrange` con **`EXCLUDE USING gist`** para impedir solapes en la base de datos (necesita `btree_gist`):

```sql
ALTER TABLE oncall_assignments ADD CONSTRAINT oncall_no_overlap
  EXCLUDE USING gist (organization_id WITH =, person_id WITH =, period WITH &&)
  WHERE (deleted_at IS NULL);
```

- Las consultas de «quién está de guardia ahora» usan `period @> now()` con índice GiST.
- Rangos semiabiertos `[inicio, fin)` siempre: un turno que acaba a las 08:00 no se solapa con el que empieza a las 08:00.

## Particionado

Candidatas, si el volumen real lo justifica: asignaciones diarias de cuadrante, auditoría y notificaciones, por año. Se decide **al crear la tabla**; añadirlo después obliga a reescribirla. Con 1,1 M filas/año, un índice bien hecho suele bastar los primeros años: no particiones por defecto, justifícalo con números.

## RLS es la segunda barrera, no la primera

El aislamiento va en el ORM (`INV-001`); RLS atrapa lo que se escape. Si RLS bloquea algo, falta fijar la organización en la sesión: **nunca** la desactives para «arreglar» una consulta.

## Autovacuum

Asignaciones de cuadrante (se regeneran al replanificar), notificaciones, sesiones y auditoría rotan mucho: baja `autovacuum_vacuum_scale_factor` en esas tablas concretas, no globalmente.

## Diagnóstico de lentitud, en este orden

1. `EXPLAIN (ANALYZE, BUFFERS)` de la consulta real con volumen realista (semilla sintética de 3000 personas), nunca con la tabla vacía.
2. ¿`Seq Scan` sobre tabla grande? Falta índice o no empieza por `organization_id`.
3. ¿Estimación de filas muy desviada? `ANALYZE`.
4. ¿Muchas consultas idénticas? **N+1**: carga anticipada.
5. ¿Solo en producción? Hinchazón, conexiones abiertas, esperas de bloqueo.

## Tipos e identificadores

| Regla | Decisión | Trampa en Laravel |
|-------|----------|-------------------|
| Instantes | `TIMESTAMPTZ` | `timestamps()` genera `timestamp` sin zona: usa `timestampsTz()` |
| Fechas civiles | `date` | No las guardes como medianoche UTC |
| Cadenas | `text` | `string()` genera `varchar(255)` |
| Importes | Entero de céntimos | Nunca `float` |
| Duraciones | Minutos enteros | Nunca `interval` en cálculos de nómina sin normalizar |
| Enumerados | `text` con `CHECK` o tabla de referencia | Evita `ENUM` nativos |
| Unicidad con nulos | `NULLS NOT DISTINCT` cuando aplique | |

- Clave interna `bigint`, **nunca** fuera de la aplicación; `public_id` ULID en toda entidad expuesta. Las FK usan la clave interna.

## Informes y exportaciones

En cola (`INV-012`), con consultas por lotes. Una exportación de nómina no puede bloquear la vista del cuadrante a primera hora del lunes.
