# <MOD> · Modelo de datos

## Entidades
Si la entidad inicial se generó con `make:module --entity`, la tabla trae `organization_id`, `public_id`, RLS y `created_at`/`updated_at` con `timestampTz` (privilegios `SELECT` e `INSERT`); el resto (columnas, `UPDATE` por columna, `deleted_at`, política de auditoría de cada columna) lo declara la especificación del módulo.

Una tabla por entidad: campo, tipo, nulo, valor por defecto, descripción.

## Relaciones
Diagrama Mermaid.

## Índices
Cada uno con la consulta que lo necesita. Un índice sin consulta es deuda.

## Checklist obligatorio
- [ ] `organization_id` en toda tabla de negocio, primera columna de los índices frecuentes.
- [ ] **Política RLS** para cada tabla nueva de negocio (`INV-001`).
- [ ] `created_at`, `updated_at` y, si procede, `deleted_at`, `created_by`, `updated_by`.
- [ ] FK, `CHECK`, `UNIQUE` y `EXCLUDE` declarados en la base de datos.
- [ ] Política de valores de auditoría del modelo (qué se registra, qué se redacta) y alias en el *morph map*.
- [ ] Tablas de solo anexar donde el histórico no deba corregirse.

### Tipos
- [ ] Instantes `TIMESTAMPTZ` (`timestampsTz()`), nunca `timestamp`.
- [ ] Fechas civiles `date`; horas plantilla `time` + zona IANA (`text`).
- [ ] Rangos de turno y guardia `tstzrange` semiabiertos, con `EXCLUDE USING gist` contra solapes.
- [ ] `text`, nunca `varchar(n)`. Enumerados con `CHECK` o tabla de referencia, nunca `ENUM`.
- [ ] Importes en céntimos enteros; duraciones en minutos enteros.
- [ ] `bigint` interno + `public_id` ULID en toda entidad expuesta.

### Datos personales
- [ ] Salud o motivo de ausencia en tabla separada y cifrada, con permiso propio y auditoría de lectura (`INV-008`). Si no aplica, dilo.

## Retención y supresión
Plazo, base legal y estrategia (anonimización si hay obligación de conservar). Entrada en el registro de actividades de `PRIVACY.md`.
