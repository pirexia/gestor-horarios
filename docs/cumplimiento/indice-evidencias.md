# Índice de evidencias

> **Estado**: BORRADOR · Última revisión: 2026-12-14 (paso 0.11, entrega 4; REQ-CORE-926).
>
> **BORRADOR SIN VALOR JURÍDICO** · Pendiente de validación del DPO (D-35).

## Reglas (DEC-155)

- **Ninguna evidencia está en Git**: este índice solo dice qué evidencia existe o se espera, qué demuestra y dónde está. En `docs/cumplimiento/` y `docs/security/` solo hay ficheros `.md` (lo comprueba `npm run lint:docs`, regla D9).
- **Ubicación**, una de dos:
  - artefacto público de GitHub, por **número de PR, SHA de commit o nombre de workflow más SHA**; nunca por la URL de una ejecución de Actions, que caduca (R-05 de la spec 0.11);
  - «**repositorio documental de la empresa, fuera de Git**», sin URL, ruta ni nombre de sistema.
- **Responsable**: por rol, nunca por nombre.
- Una fila con «pendiente» en «Última revisión» describe una evidencia **que todavía no existe**: no acredita nada hasta que se genere y se revise.
- Las referencias a PR de este índice se han tomado del plan (§12) el 2026-12-14; su comprobación en GitHub queda para la revisión del cierre del paso 0.11.

## Evidencias

| ID | Qué demuestra | Tipo | Ubicación | Responsable (rol) | Periodicidad | Última revisión |
|----|---------------|------|-----------|-------------------|--------------|-----------------|
| EV-001 | Que cada check requerido del CI falla cuando debe (norma del 0.6): CMP-005, CMP-006, CMP-008 | PR desechable cerrado sin mezclar | GitHub, PR #10 (paso 0.6) | Mantenedor del repositorio | Al añadir o cambiar un check requerido | 2026-12-14 (referencia tomada del plan) |
| EV-002 | Flujos de CI con acciones fijadas por SHA y permisos mínimos: análisis estático, tests, E2E real, Trivy, Semgrep y CodeQL (CMP-005, CMP-006, CMP-007, CMP-017, CMP-043) | PR y workflows | GitHub, PR #9 (commit `a7d82b7`); workflows `ci-api`, `ci-web`, `ci-e2e-real`, `dependency-scan` y `sast` en ese SHA | Mantenedor del repositorio | Al cambiar un workflow | 2026-12-14 (referencia tomada del plan) |
| EV-003 | Aislamiento por organización (RLS, scope, caché y colas) con tests sobre PostgreSQL real y E2E real (CMP-001, CMP-010, CMP-015, CMP-038, CMP-039) | PR | GitHub, PR #32, #44, #46, #58 y #60 (paso 0.7) | Mantenedor del repositorio | Cada PR (los tests corren en el CI) | 2026-12-14 (referencia tomada del plan) |
| EV-004 | Modelo de datos núcleo: privilegios explícitos, tipos, auditoría particionada y reversión de migraciones probada (CMP-001, CMP-003, CMP-004, CMP-014, CMP-042) | PR | GitHub, PR #72, #76, #86 y #87 y el PR de la entrega 4 del paso 0.8 | Mantenedor del repositorio | Cada PR | 2026-12-14 (referencia tomada del plan) |
| EV-005 | Auditoría transversal de escrituras y lecturas sensibles, rastro de plataforma e i18n (CMP-003, CMP-004, CMP-034, CMP-039) | PR | GitHub, PR #97, #98, #100 y #102 y el PR de cierre del paso 0.9 | Mantenedor del repositorio | Cada PR | 2026-12-14 (referencia tomada del plan) |
| EV-006 | Generador de módulos y tests de arquitectura: rutas con permiso, frontera y propiedad de tablas (CMP-001) | PR | GitHub, PR #110, #112 y #114 y el PR de cierre del paso 0.10 | Mantenedor del repositorio | Cada PR | 2026-12-14 (referencia tomada del plan) |
| EV-007 | Seguridad del repositorio activada: *secret scanning* con *push protection*, alertas y PR de seguridad de Dependabot y *private vulnerability reporting* (CMP-005, CMP-010) | Captura de la configuración | Repositorio documental de la empresa, fuera de Git | Mantenedor del repositorio | Anual y al cambiar la configuración | pendiente (configuración activada en el paso 0.1; captura no generada) |
| EV-008 | Protección de `develop`, `staging` y `main` con los checks requeridos (CMP-008) | Captura de la configuración | Repositorio documental de la empresa, fuera de Git | Mantenedor del repositorio | Anual y al cambiar un check requerido | pendiente (protección aplicada en el paso 0.6; captura no generada) |
| EV-009 | Validación del DPO del RAT y de los textos legales (D-35) (CMP-012, CMP-028, CMP-035) | Acta de validación | Repositorio documental de la empresa, fuera de Git | DPO | Antes de producción y a cada cambio de un tratamiento | pendiente (paso 1.20) |
| EV-010 | EIPD revisada por el DPO (CMP-036) | Informe | Repositorio documental de la empresa, fuera de Git | DPO | Antes de producción y a cada cambio relevante | pendiente (paso 1.20) |
| EV-011 | Restauración probada con RTO y RPO medidos (CMP-009, CMP-013, CMP-044) | Informe de prueba | Repositorio documental de la empresa, fuera de Git | Responsable de sistemas | Antes de producción y periódica, con la frecuencia que fije el plan de continuidad | pendiente (pasos 0.13 y 1.20) |
| EV-012 | Pentest interno con OWASP ASVS nivel 2 (CMP-006, CMP-018) | Informe (no público: contiene hallazgos) | Repositorio documental de la empresa, fuera de Git | Mantenedor del repositorio | Antes de producción y en cada cierre de fase | pendiente (paso 1.20) |
| EV-013 | Prueba de carga con 3.000 personas (CMP-045) | Informe de prueba | Repositorio documental de la empresa, fuera de Git | Mantenedor del repositorio | Antes de producción | pendiente (paso 1.20) |
| EV-014 | E2E contra Entra ID real en staging, con *overage* de grupos (D-32) (CMP-002) | Informe de prueba | Repositorio documental de la empresa, fuera de Git | Mantenedor del repositorio | Antes de producción y al cambiar la integración | pendiente (paso 1.20) |
| EV-015 | Acuerdos de encargo o condiciones contractuales con los terceros que tratan datos (Microsoft y proveedor de correo) (CMP-041) | Contrato | Repositorio documental de la empresa, fuera de Git | DPO y dirección | Al contratar o renovar | pendiente (pasos 0.13 y 1.16) |
| EV-016 | Información previa a la plantilla entregada y acreditada (CMP-028) | Documento y acuse | Repositorio documental de la empresa, fuera de Git | DPO | Antes de producción y antes de ampliar el tratamiento | pendiente (paso 1.20) |
| EV-017 | Validación del perfil laboral de España y de Portugal por la asesoría laboral (CMP-020 a CMP-023, CMP-025, CMP-026, CMP-029 a CMP-033) | Informe | Repositorio documental de la empresa, fuera de Git | Asesoría laboral | Al cargar el perfil y a cada cambio de convenio o de ley | pendiente (paso 1.11) |
| EV-018 | Cumplimiento de WCAG 2.2 AA en las pantallas entregadas (CMP-019) | Informe de revisión | Repositorio documental de la empresa, fuera de Git | Mantenedor del repositorio | Por entrega con interfaz | pendiente (desde el paso 1.7) |
