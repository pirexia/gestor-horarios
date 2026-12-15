# Plan de continuidad del servicio (BCP)

> **Estado**: BORRADOR · Última revisión: 2026-12-15 (paso 0.12, entrega 7; REQ-CORE-959: despliegue por digest y reversión de imágenes). Los procedimientos y las mediciones están **pendientes de los pasos 0.13 y 1.20**.
>
> **BORRADOR SIN VALOR JURÍDICO** · Pendiente de validación del DPO (D-35).
>
> Nivel producto (OPEN-11-04 A): objetivos, estrategia y componentes. La infraestructura concreta, las ubicaciones de las copias, los contactos y los resultados de las pruebas viven fuera de Git (EV-011 y EV-023 del [índice de evidencias](../../cumplimiento/indice-evidencias.md)). Marco: ISO 22301 (D-26); filas CMP-013, CMP-014, CMP-015 y CMP-044 de la [matriz de normas](../../cumplimiento/matriz-normas.md).

## 1. Alcance

El servicio Gestor de Horarios en producción. Hoy **no existe** ninguna máquina de staging ni de producción (fase 0): el paso 0.12 dejó las unidades de despliegue y su reversión por digest, validadas en CI; este plan fija lo decidido para que los pasos 0.13 y 1.20 construyan las máquinas, las copias y la restauración y lo prueben. Nada de lo que sigue se debe leer como implementado salvo que lo diga.

## 2. Objetivos: RTO y RPO

| Objetivo | Valor | Qué significa | Fuente |
|----------|-------|---------------|--------|
| **RTO** (tiempo máximo de recuperación) | **4 h** | Desde la declaración de la interrupción hasta el servicio de nuevo disponible | D-23 |
| **RPO** (pérdida máxima de datos) | **1 h** | Datos confirmados que, como mucho, pueden perderse | D-23 |

Ambos son **objetivos decididos, no medidos**. Se dan por cumplidos solo con una restauración probada y medida (apartado 4).

## 3. Estrategia de copia

| Elemento | Decisión | Estado |
|----------|----------|--------|
| Copia completa | Diaria (D-23) | Pendiente del paso 0.13 |
| Archivo continuo de WAL | Continuo, para recuperar a un instante (PITR) y cumplir el RPO (D-23) | Pendiente del paso 0.13 |
| Ubicación, cifrado y retención de las copias | Las decide y documenta la empresa (D-20) | Fuera de Git (EV-023); retención [PVJ] (CMP-OPEN-03) |

## 4. Restauración

- **Restauración probada antes de producción** (D-23; plan §7.1): no se pasa a producción sin una prueba completa con el RTO y el RPO **medidos** (EV-011, paso 1.20).
- **Procedimiento técnico**: [`RUNBOOK.md`](../../../RUNBOOK.md) §7, **pendiente del paso 0.13**. No se escribe un procedimiento antes de que existan las copias (DEC-158).
- **Periodicidad de las pruebas** posteriores: la fija la empresa en su versión del plan; este documento no da cifra.
- **Verificación tras restaurar** (a concretar en el paso 0.13): la aplicación arranca, la RLS sigue activa con los roles de base de datos correctos, las particiones de auditoría del año existen ([`RUNBOOK.md`](../../../RUNBOOK.md) §1) y los trabajos en cola se procesan.

## 5. Componentes y cómo se recuperan

| Componente | Papel | Cómo se recupera | Fuente |
|------------|-------|------------------|--------|
| PostgreSQL | **Única fuente de verdad**: datos de negocio, auditoría (`audit_logs`, `platform_audit_logs`) y colas (driver `database`) | Desde la copia y el WAL (apartados 3 y 4) | D-23; D-28; [ADR-003](../../adr/ADR-003-modelo-de-datos-nucleo.md); [ADR-004](../../adr/ADR-004-auditoria-transversal.md) |
| Redis | Solo caché con prefijo por organización | **Se reconstruye vacío**: no guarda nada que no pueda reconstruirse | Plan §7.1; CMP-015 (revisar al fijar el almacén de sesiones, paso 1.2) |
| API, *worker* y planificador | Aplicación sin estado | Se vuelve a desplegar la imagen de la versión vigente; los *workers* procesan los trabajos de la versión anterior | Plan §7.4; CMP-042; unidades Quadlet y despliegue por digest del paso 0.12 ([`RUNBOOK.md`](../../../RUNBOOK.md) §8, validado en CI y no en un servidor) |
| Frontend | Estáticos | Se vuelve a desplegar la imagen por digest | Paso 0.12 (unidad `horarios-web`; [`RUNBOOK.md`](../../../RUNBOOK.md) §8, validado en CI y no en un servidor) |
| Configuración y secretos | Variables de entorno, contraseñas de roles de base de datos, clave de cifrado de la aplicación | Desde el gestor de secretos de la empresa, nunca desde Git. Sin la clave de cifrado no se pueden leer los datos cifrados: su custodia es parte de este plan | `CLAUDE.md` §4 y §6; plan §10; [`RUNBOOK.md`](../../../RUNBOOK.md) §5 |
| Servicios externos (Entra ID, correo, Teams, Nager.Date) | Integraciones | No se restauran: el servicio debe degradarse sin perder datos ([proveedores](proveedores.md) §2) | [`RUNBOOK.md`](../../../RUNBOOK.md) §9, pendiente de los pasos 1.4 y 1.16 |

## 6. Reversión por entrega

Cada entrega tiene su reversión probada (`CLAUDE.md` §10; CMP-014):

- Migraciones *expand/contract*: el esquema es compatible con la versión anterior y la nueva, así que **se revierte el código, no el esquema** ([`RUNBOOK.md`](../../../RUNBOOK.md) §3).
- Despliegue y reversión en servidores: [`RUNBOOK.md`](../../../RUNBOOK.md) §8: reversión volviendo al digest anterior, verificada en CI y **no en un servidor** (paso 0.13).

## 7. Escenarios

| Escenario | Respuesta prevista |
|-----------|--------------------|
| Pérdida o corrupción de la base de datos | Restauración a un instante anterior (PITR) dentro del RPO |
| Error lógico de una versión (datos mal escritos) | Reversión del código (apartado 6) y, si hace falta, recuperación selectiva desde la copia; el rastro de auditoría identifica qué cambió |
| Caída de un servidor o del entorno | Despliegue de las imágenes en la infraestructura de reserva que defina la empresa y restauración de la base de datos (fuera de Git, EV-023) |
| Incidente de seguridad (compromiso, fuga, secreto expuesto) | [Respuesta a incidentes](respuesta-incidentes.md): preservar la evidencia **antes** de restaurar |
| Tercero caído | Degradación del apartado 5; sin restauración |

## 8. Roles

| Rol | Papel |
|-----|-------|
| Responsable de sistemas | Declara la interrupción, ejecuta la restauración y mide RTO y RPO |
| Mantenedor del proyecto | Reversión de código, diagnóstico de la aplicación y verificación tras restaurar |
| Dirección | Decide la activación del plan cuando la interrupción afecta al negocio |
| DPO | Interviene si la interrupción implica pérdida o exposición de datos personales |

Quién ocupa cada rol y cómo se le localiza: fuera de Git (EV-023).

## 9. Revisión

Se revisa tras cada prueba de restauración, tras cada interrupción real, al cambiar la infraestructura (paso 0.13) y con el ciclo del [`README.md`](README.md) de esta carpeta.
