---
name: auditoria
description: Reglas de auditoría de INV-003 y de lectura de datos sensibles. Úsala al crear o cambiar un endpoint que cree, modifique, borre o LEA datos de personas, ausencias con motivo, compensaciones o exportaciones, al crear un modelo o una tabla nueva, y al publicar o cambiar un cuadrante, aunque el usuario no pida auditoría explícitamente.
---

# Auditoría

`INV-003`: toda creación, modificación y borrado se audita, y también la **lectura** de datos sensibles: motivo de una ausencia, datos de salud, compensaciones e importes de guardia, exportaciones para la nómina. Sin rastro no se puede responder ante la AEPD, la CNPD, la Inspección de Trabajo ni una auditoría ISO 27001 (A.8.15) de quién vio o cambió qué.

> La infraestructura (`apps/api/app/Support/Audit/`, interfaz `Auditable`, `AuditRecorder`) se construye en la fase 1 siguiendo el patrón de plataforma-educativa. Hasta entonces, estas reglas son el contrato.

## Cómo se audita

- **Escritura automática**: el modelo implementa `Auditable` y declara **qué valores se registran** (`auditValuePolicy()`), sin valor por defecto a propósito: un modelo que no lo declara rompe el test de arquitectura.
- **Escritura explícita**: `AuditRecorder::record($model, $event, $changes, $context)` para eventos de negocio: `published`, `approved`, `rejected`, `swapped` (intercambio de guardia), `exported`.
- **Lectura**: `AuditRecorder::recordRead(...)` deja una fila `read` **sin valores**, **antes** de devolver los datos. Si la fila no se escribe, no sale ningún dato. Con cupo de lecturas por usuario (`429` con `Retry-After`) para que el rastro no sirva de sondeo.
- **Backoffice de plataforma**: su rastro es propio (`admin_action_logs`), con motivo obligatorio en el acceso *break-glass*.

## Qué se registra y qué NUNCA

- El registro es inmutable: se evita que entre lo que reidentifica y se purga la fila entera al vencer la retención.
- `context` de una lectura: finalidad, recuentos y códigos; **nunca** nombres, diagnósticos ni el motivo de una ausencia.
- Secretos redactados por patrón global (`*password*`, `*token*`, `*secret*`, `*_key`, `*totp*`, `*recovery_code*`, `*webhook_url*`).
- Datos de salud: el detalle de la fila no lleva el contenido (`INV-008`).

## Específico de este dominio

- **Publicar un cuadrante** y **cada cambio sobre uno publicado** (`INV-005`): quién, cuándo, qué asignación cambia de qué a qué y el motivo. Es la prueba ante una reclamación laboral.
- **Intervenciones de guardia y compensación**: alta, corrección y aprobación con valores (horas, importe en céntimos), porque alimentan la nómina.
- **Aprobaciones** (D-14): cada paso de la cadena, con el aprobador y la decisión.
- **Cambios de rol y de ámbito** de un usuario, y los vínculos con Entra ID (alta, desvinculación, JIT).

## Tablas de solo anexar

Registros que no deben corregirse ni borrarse (intervenciones ya exportadas a nómina, historial de publicaciones de cuadrante, restablecimientos de MFA): sin `updated_at` ni `deleted_at` y `REVOKE UPDATE, DELETE` al rol de aplicación. Un error se corrige con otro registro que lo anula.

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
- [ ] ¿Tests de que la fila existe, no contiene valores personales y un fallo de escritura impide la respuesta?
