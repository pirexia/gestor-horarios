---
name: auditoria
description: Reglas de auditoría de INV-003 y de lectura de datos sensibles. Úsala al crear o cambiar un endpoint que cree, modifique, borre o LEA datos de personas, ausencias con motivo, compensaciones o exportaciones, al crear un modelo o una tabla nueva, y al publicar o cambiar un cuadrante, aunque el usuario no pida auditoría explícitamente.
---

# Auditoría

`INV-003`: toda creación, modificación y borrado se audita, y también la **lectura** de datos sensibles: motivo de una ausencia, datos de salud, compensaciones e importes de guardia, exportaciones para la nómina. Sin rastro no se puede responder ante la AEPD, la CNPD, la Inspección de Trabajo ni una auditoría ISO 27001 (A.8.15) de quién vio o cambió qué.

> La infraestructura (`apps/api/app/Support/Audit/`, interfaz `Auditable`, `AuditRecorder`, `PlatformAuditRecorder`) existe desde el paso 0.9 (spec `docs/specs/0.9-auditoria-i18n.md`, ADR-004). Los módulos la usan; no la reinventan.

## Cómo se audita

- **Escritura automática**: el modelo implementa `Auditable` y declara **qué valores se registran** (`auditValuePolicy()`), sin valor por defecto a propósito: un modelo que no lo declara rompe el test de arquitectura.
- **Escritura explícita**: `AuditRecorder::record($model, $event, $changes, $context)` para eventos de negocio: `published`, `approved`, `rejected`, `swapped` (intercambio de guardia), `exported`.
- **Lectura**: `AuditRecorder::recordRead(...)` deja una fila `read` **sin valores**, **antes** de devolver los datos. Si la fila no se escribe, no sale ningún dato. Con cupo de lecturas por usuario y organización (30 por minuto, `AUDIT_READ_QUOTA_PER_MINUTE`; `429` con `Retry-After`, sin dato ni fila) para que el rastro no sirva de sondeo; el cupo solo es fiable con `CACHE_STORE=redis`. Sin usuario autenticado, `recordRead` deniega (403). Los atributos de `sensitiveAttributes()` están fuera de `toArray`/`toJson` y su acceso sin fila `read` previa lanza error; la finalidad es un código del registro cerrado `purposes` que declara el endpoint, nunca el cliente.
- **Misma transacción y en cerrado**: la fila se inserta con la sentencia de negocio; si falla, se revierte todo. Sin contexto de organización, sin transacción o con otra conexión, error tipado y nada se escribe.
- **Sin modelo** (escritor de `app/Support`): `AuditRecorder::recordExplicit($tabla, $id, $evento, …)`, solo desde los ficheros declarados `explicita` en el mapa de cobertura. `read` no se escribe por aquí ni por `record()`: solo `recordRead()`.
- **Plataforma**: `PlatformAuditRecorder` escribe en `platform_audit_logs` (ver más abajo). El backoffice del 1.6 añade su propio rastro de *break-glass* con motivo obligatorio.

## Eventos, `changes` y `context`

- Los códigos de evento son un **registro cerrado** (`config/audit.php`, `events`): `created`, `updated`, `deleted`, `restored`, `read` y `role_permissions.synced`; cada módulo añade los suyos en su proveedor, con las claves admitidas de `context` y su tipo (`code`, `int`, `bool`, `ulid`). `origin` y `command` los pone el sistema.
- `changes`: `{"col": {"before", "after"}}` para columnas con política `valor`; `{"col": {"changed": true}}` para las `oculto`. Los valores de un evento explícito son escalares y de longitud acotada. La redacción por patrón va por encima de la política.
- Actor y correlación (`audit_actor_user_id`, `audit_request_id`) los resuelve el sistema; en una cola o en consola el actor es `sistema`. Nunca los pases tú.

## Vías prohibidas

Un modelo `Auditable` se escribe **por instancia** (`save`, `update`, `delete`, `restore`, `increment`). Fuera de `app/Support` T-17 veta `update`/`delete` masivos, `insert`, `upsert`, `touch(col)`, `toBase`, `saveQuietly`/`withoutEvents`/`Event::fake` y `DB::`; en ejecución, una sentencia sin el testigo del gancho previo lanza error. En tests, `Event::fakeExcept` o `fakeFor`. `MassPrunable` no es compatible.

## Mapa de cobertura (REQ-CORE-058)

Cada tabla de organización figura en `config/audit.php › coverage` con su vía: `modelo`, `explicita`, `plataforma` o `pendiente` (con el paso responsable y la lista cerrada de privilegios de escritura admitidos). Quien crea el modelo o el escritor cambia la entrada **en la misma entrega**, con tests que citen `INV-003` y la tabla. Un privilegio de escritura de `horarios_app` o `horarios_platform` sobre una tabla sin vía declarada hace fallar el test. Pendiente a 2026-12: `users`, `user_identities`, `roles`, `role_assignments`, `branches`, `people`, `organizations`, `module_subscriptions` y `role_permissions` propios (#90).

## Rastro de plataforma

`platform_audit_logs` (sin `organization_id` ni RLS; organización afectada sin FK) lo escribe solo `horarios_platform`, con registro cerrado de eventos (`platform_events`): purga y comandos `queue:*` y poda. Fila de **inicio confirmada antes** de operar (si no se puede escribir, el comando no se ejecuta) y fila de **fin** con recuentos (aproximados con *workers* concurrentes). Nunca identificadores de trabajos ni *payloads*. `queue:clear` y `queue:retry-batch` están vetados. Tarea programada nueva con un comando auditado: `->before(PlatformAuditOrigin::markScheduler(...))`.

## Qué se registra y qué NUNCA

- El registro es inmutable frente a `horarios_app` y `horarios_platform` (no frente a `horarios_owner`, riesgo R-12 aceptado): se evita que entre lo que reidentifica y se purga la fila entera al vencer la retención.
- `context` de una lectura: finalidad, recuentos y códigos; **nunca** nombres, diagnósticos ni el motivo de una ausencia.
- Secretos redactados por patrón global (`*password*`, `*token*`, `*secret*`, `*_key`, `*totp*`, `*recovery_code*`, `*webhook_url*`).
- Datos de salud: el detalle de la fila no lleva el contenido (`INV-008`).

## Específico de este dominio

- **Publicar un cuadrante** y **cada cambio sobre uno publicado** (`INV-005`): quién, cuándo, qué asignación cambia de qué a qué y el motivo. Es la prueba ante una reclamación laboral.
- **Intervenciones de guardia y compensación**: alta, corrección y aprobación con valores (horas, importe en céntimos), porque alimentan la nómina.
- **Aprobaciones** (D-14): cada paso de la cadena, con el aprobador y la decisión.
- **Cambios de rol y de ámbito** de un usuario, y los vínculos con Entra ID (alta, desvinculación, JIT).

## Tablas de solo anexar

Registros que no deben corregirse ni borrarse (intervenciones ya exportadas a nómina, historial de publicaciones de cuadrante, restablecimientos de MFA): sin `updated_at` ni `deleted_at` y `REVOKE UPDATE, DELETE` al rol de aplicación. Un error se corrige con otro registro que lo anula. `audit_logs` es el modelo: `INSERT` por columna sin `id` ni `created_at` (lo fija un disparador) y sin `UPDATE`/`DELETE`.

## Errores característicos

- Auditar el alta y olvidar la lectura: un `GET` de una ausencia que devuelve el motivo sin fila `read`.
- Escribir la fila después de enviar los datos, o solo cuando todo va bien.
- Meter el dato en `context` «para que sea útil».
- Olvidar la exportación, o auditarla sin decir qué periodo y qué personas incluía.
- Lecturas disparadas solas por la interfaz (sondeo, montaje), que llenan el rastro de ruido.

## Antes de cerrar

- [ ] ¿Cada alta, cambio y borrado deja fila?
- [ ] ¿Cada lectura sensible escribe `read` antes de devolver y tiene cupo?
- [ ] ¿`context` solo lleva finalidad, recuentos y códigos?
- [ ] ¿Tablas históricas de solo anexar?
- [ ] ¿Entrada en el mapa de cobertura y test `INV-003`?
- [ ] ¿Tests de que la fila existe, no contiene valores personales y un fallo de escritura impide la respuesta?
