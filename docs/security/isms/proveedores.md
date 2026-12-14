# Proveedores y terceros

> **Estado**: BORRADOR · Última revisión: 2026-12-14 (paso 0.11, entrega 5; REQ-CORE-927).
>
> **BORRADOR SIN VALOR JURÍDICO** · Pendiente de validación del DPO (D-35).
>
> Nivel producto (OPEN-11-04 A): terceros que cita el plan y qué se les exige. Sin datos contractuales: los contratos y acuerdos de encargo son evidencia fuera de Git (EV-015 del [índice de evidencias](../../cumplimiento/indice-evidencias.md)).

## 1. Reparto con el RAT

Este documento mira a los terceros desde la **seguridad del servicio** (qué acceso o integración tienen, qué pasa si fallan, qué se les exige). **Qué datos personales recibe cada uno y si es encargado del tratamiento** está en [`PRIVACY.md`](../../../PRIVACY.md) §4 y no se repite aquí (DEC-152).

## 2. Terceros

| Tercero | Servicio para el producto | Integración | ¿Recibe datos personales? | Si falla | Desde |
|---------|---------------------------|-------------|---------------------------|----------|-------|
| Microsoft: Entra ID | Identidad corporativa por OIDC (D-12, D-13) | La API valida los tokens; secreto o certificado de la aplicación cifrado por organización, nunca en Git (plan §10) | Sí: ver [`PRIVACY.md`](../../../PRIVACY.md) §4 | No pueden entrar los usuarios de Entra; los usuarios locales con MFA sí. Degradación pendiente del paso 1.4 ([`RUNBOOK.md`](../../../RUNBOOK.md) §9) | Paso 1.4 |
| Microsoft: Teams (Workflows) | Avisos a canales de equipo (D-33) | Llamada saliente a la URL del Workflow de cada equipo, guardada cifrada; sin bot ni Graph | Sí: ver [`PRIVACY.md`](../../../PRIVACY.md) §4 | Los avisos a Teams no llegan. Previsto: los avisos en la aplicación y por correo siguen; degradación pendiente del paso 1.16 | Paso 1.16 |
| Correo: SMTP de la empresa o Microsoft 365 (D-21) | Envío de avisos por correo | SMTP autenticado o envío por Graph con una cuenta de servicio, desde colas (INV-012) | Sí: ver [`PRIVACY.md`](../../../PRIVACY.md) §4 | Previsto: el envío va por colas y se reintenta; degradación pendiente del paso 1.16 | Paso 1.16 |
| Nager.Date | Festivos nacionales y regionales tras la interfaz `HolidayProvider` (D-07) | Consulta saliente por país y año | **No** (plan §7.3) | No se proponen festivos nuevos; los publicados siguen en la base de datos (D-07) y se pueden cargar por CSV | Paso 1.10 |
| GitHub | Repositorio público, CI (Actions), *secret scanning*, alertas de dependencias, CodeQL y, desde el paso 0.12, registro de imágenes | Origen del código y de las imágenes que se despliegan. En CI solo `GITHUB_TOKEN` con permisos mínimos; en servidores, credencial de solo lectura de paquetes fuera de Git (plan §10) | **No**: ningún dato real (D-04; `CLAUDE.md` §4) | No se pueden integrar ni desplegar cambios; el servicio desplegado sigue funcionando | En uso (paso 0.1) |
| Renovate (aplicación de GitHub) | Propuestas de actualización de dependencias (plan §10) | Lee el repositorio y abre PR; nunca mezcla (`automerge: false`) | **No** | No llegan propuestas de actualización; las alertas de seguridad siguen por Dependabot | En uso (paso 0.6) |
| Dependencias de software (paquetes de Composer y npm, imágenes base) | Bibliotecas y entorno de ejecución | Fijadas por fichero de bloqueo; escaneadas con Trivy; acciones de CI fijadas por SHA | No se les envían datos: se ejecutan dentro del servicio | Riesgo de cadena de suministro ([análisis de riesgos](analisis-riesgos.md), RSK-04) | En uso |

El alojamiento de staging y producción es de la propia empresa (D-20): no hay proveedor de alojamiento.

## 3. Qué se exige a cada tercero

| Requisito | Aplica a | Fuente |
|-----------|----------|--------|
| Acuerdo de encargo o condiciones contractuales que cubran el tratamiento, antes de enviarle datos reales | Terceros que reciben datos personales | Plan §7.3; EV-015 |
| Transferencias internacionales identificadas y con garantías | Terceros que reciben datos personales | **[PVJ]** (CMP-OPEN-14) |
| Credenciales del servicio fuera de Git, cifradas en la base de datos o en el gestor de secretos del servidor, y revocables | Todos los que requieren credencial | `CLAUDE.md` §4 y §6; plan §10 |
| Integración tras una interfaz propia, para poder sustituir al proveedor | Proveedores de festivos y de correo; toda dependencia nueva | D-07; `CLAUDE.md` §1 |
| Licencia compatible con software propietario, mantenimiento activo y publicaciones recientes | Dependencias | `CLAUDE.md` §1 |
| Ningún dato real ni secreto en servicios de desarrollo | GitHub y Renovate | D-04; `CLAUDE.md` §4 |

## 4. Altas, revisión y bajas

- **Alta**: un tercero nuevo exige una decisión registrada (D-xx o ADR), su fila aquí y, si recibe datos personales, su ficha en [`PRIVACY.md`](../../../PRIVACY.md) §4 y la revisión del DPO, en el mismo PR.
- **Revisión**: con el ciclo del [`README.md`](README.md) de esta carpeta, y al renovar un contrato o cambiar el servicio del tercero. Las condiciones contractuales concretas se revisan fuera de Git.
- **Baja**: se revocan sus credenciales, se retira la integración y se actualizan este documento y el RAT.
