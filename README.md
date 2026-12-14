# Gestor de Horarios

Aplicación web para planificar los **horarios del personal**, las **guardias de los equipos**, el **teletrabajo** y las **ausencias** en empresas de IT con varias delegaciones (branches) y personal en varios países.

> **Estado:** fase 0 (cimientos). Hay esqueleto de API y web, aislamiento por organización y modelo de datos núcleo; todavía no hay funcionalidad de usuario. El plan de trabajo está en [`PLAN-IMPLEMENTACION.md`](PLAN-IMPLEMENTACION.md).

## Qué hará

- Estructura: organización → branches (con código propio) → departamentos → equipos → personas.
- Cuadrantes semanales y mensuales con validación automática (horas, cupos de teletrabajo, presencia mínima, descansos).
- Guardias con varios turnos por día, clasificación regular o no regular, intercambios, intervenciones y compensación.
- Festivos por ubicación de cada persona, cargados de fuentes oficiales.
- Identidad local (con MFA obligatoria) y Microsoft Entra ID.
- Avisos por correo, en la aplicación y en canales de Microsoft Teams, más un feed iCal personal.
- Modular: cada funcionalidad es un módulo que se activa por organización.
- Diseñada para RGPD, ISO/IEC 27001, 27701 y 22301, y WCAG 2.2 AA.

## Stack

Laravel 13 (PHP 8.4) · Vue 3 + TypeScript + Vite · Tailwind + shadcn-vue · PostgreSQL 19 (RLS) · Redis · Podman / Quadlet.

## Documentación

| Documento | Contenido |
|-----------|-----------|
| [`PLAN-IMPLEMENTACION.md`](PLAN-IMPLEMENTACION.md) | Decisiones, módulos, cumplimiento y pasos |
| [`CLAUDE.md`](CLAUDE.md) | Normas de trabajo del proyecto |
| [`SYSADMIN.md`](SYSADMIN.md) | Entorno, servicios, roles de base de datos y operación |
| [`ARCHITECTURE.md`](ARCHITECTURE.md) | Visión, capas, aislamiento por organización, módulos y sus reglas de frontera, flujos y decisiones (ADR) |
| [`CONTRIBUTING.md`](CONTRIBUTING.md) | Cómo se trabaja: ramas, commits, PR, tests, creación de módulos con `make:module` y comprobación de la documentación |
| [`CHANGELOG.md`](CHANGELOG.md) | Cambios por versión |
| [`RUNBOOK.md`](RUNBOOK.md) | Procedimientos de operación: particiones anuales de auditoría, comandos de colas que no pueden auditar y actuación ante una fuga sospechada, un secreto expuesto y las colas |
| [`SECURITY.md`](SECURITY.md) | Cómo notificar una vulnerabilidad (canal privado) y resumen de controles |
| [`PRIVACY.md`](PRIVACY.md) | Registro de actividades de tratamiento (RAT); borrador sin valor jurídico hasta la validación del DPO |
| [`docs/cumplimiento/`](docs/cumplimiento/README.md) | Expediente de cumplimiento: matriz de normas, preguntas jurídicas abiertas e índice de evidencias (sin evidencias en Git) |

## Seguridad

Este repositorio es público. **No contiene ni contendrá datos reales, secretos ni información interna de ninguna empresa.** Para notificar una vulnerabilidad, sigue [`SECURITY.md`](SECURITY.md): *Private vulnerability reporting* (pestaña *Security* del repositorio), nunca un issue público.

## Licencia

Software propietario. Todos los derechos reservados. Ver [`LICENSE`](LICENSE).
