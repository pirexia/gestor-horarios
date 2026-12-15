# Política de seguridad

> **Estado**: VIGENTE (política de notificación) y BORRADOR (sección legal) · Última revisión: 2026-12-14 (paso 0.11, entrega 3; REQ-CORE-919).

Este repositorio es **público**. Este documento dice cómo notificar una vulnerabilidad, qué cubre esa política y qué controles de seguridad muestra ya el código. No describe infraestructura, versiones desplegadas ni hallazgos abiertos.

## 1. Notificar una vulnerabilidad

El **único canal** es *Private vulnerability reporting* de GitHub: pestaña **Security** del repositorio, botón *Report a vulnerability*.

- **Nunca** en un issue, un pull request, un comentario, una discusión ni un mensaje público: un aviso público expone el fallo antes de que exista corrección.
- Incluye, si puedes: qué has encontrado, en qué fichero o endpoint, cómo reproducirlo con **datos sintéticos**, qué impacto crees que tiene y, si lo tienes, una propuesta de corrección.
- No incluyas secretos, credenciales ni datos de personas reales, ni siquiera como prueba.
- **Respuesta**: se acusa recibo y se informa del estado de la notificación por el mismo canal. No se fijan plazos numéricos mientras el proyecto tenga un solo mantenedor; la cifra queda **pendiente de decidir antes de producción** (paso 1.20).

### Reporting a vulnerability (English)

Please use **GitHub private vulnerability reporting** (the repository's *Security* tab, then *Report a vulnerability*). It is the only supported channel. Do not open a public issue, pull request or comment, and do not include real personal data or secrets in your report. Describe the affected file or endpoint, the steps to reproduce with synthetic data and the impact you expect. We acknowledge reports and report their status through the same channel; no numeric response times are committed yet. The rest of this document is in Spanish (es-ES).

## 2. Versiones soportadas

Hoy **no hay ninguna versión publicada**: el proyecto está en la fase 0 (cimientos) y no hay etiquetas. Cuando existan, se publicarán con etiquetas semver sobre `main` y esta sección dirá cuáles reciben correcciones de seguridad.

## 3. Alcance

**Dentro**: el código y la documentación de este repositorio (API, web, migraciones, configuración y flujos de CI).

**Fuera**:

- La infraestructura de quien despliegue el producto y sus servidores (D-20).
- Los servicios de terceros que el producto integra (Microsoft, GitHub, proveedores de correo): se notifican a su propietario.
- Ataques de ingeniería social, denegación de servicio y pruebas físicas.
- Hallazgos de herramientas automáticas sin una explotación demostrada.

## 4. Puerto seguro y conducta

Este apartado es un **borrador de buena fe**:

- Solo se prueba con **instancias propias** (por ejemplo, el entorno local descrito en [`SYSADMIN.md`](SYSADMIN.md)). Nunca contra una instancia de terceros.
- No se accede, descarga ni conserva más información que la imprescindible para demostrar el fallo, y nunca datos de terceros.
- No se hace pública la vulnerabilidad hasta que se haya corregido o se haya acordado la divulgación por el canal de la notificación.
- Quien notifique con buena fe y siga estas reglas no será objeto de acciones por parte del proyecto por ese motivo. Esta declaración no tiene valor jurídico mientras no se valide.

**BORRADOR SIN VALOR JURÍDICO** · Pendiente de validación del DPO (D-35).

## 5. Resumen de controles

Resumen a nivel de producto de lo que el código público ya muestra o de lo que está decidido. Cada fila dice su estado; **nada «previsto» se debe leer como existente**. Detalle en [`ARCHITECTURE.md`](ARCHITECTURE.md) y en los ADR ([ADR-001](docs/adr/ADR-001-estructura-de-la-api.md), [ADR-002](docs/adr/ADR-002-aislamiento-por-organizacion.md), [ADR-003](docs/adr/ADR-003-modelo-de-datos-nucleo.md) y [ADR-004](docs/adr/ADR-004-auditoria-transversal.md)).

| Control | Estado |
|---------|--------|
| Aislamiento por organización: seguridad a nivel de fila en la base de datos (barrera primaria), *scope* en el modelo y caché con prefijo por organización; falla en cerrado sin contexto (INV-001, ADR-002) | Implementado |
| Roles de base de datos con privilegios mínimos explícitos; la aplicación no usa un superusuario ni un rol con `BYPASSRLS` (ADR-002, ADR-003) | Implementado |
| Autorización con ámbito y denegación por defecto: las rutas de módulo exigen un permiso y los alias provisionales deniegan hasta que existan los resolutores de ámbito (INV-002) | Implementado como regla y denegación; resolutores de ámbito, **previstos** (paso 1.5) |
| Auditoría de solo anexar de escrituras y de lecturas sensibles, en la misma transacción que el cambio y con fallo en cerrado (INV-003, ADR-004) | Implementado |
| Manejo de errores sin revelar si un recurso existe en otra organización (404 uniforme) | Implementado |
| Cola de trabajos con la organización estampada en cada trabajo y excepciones saneadas, sin valores de consulta | Implementado |
| Frontend sin almacenamiento persistente de datos de personas en el navegador (ESLint prohíbe el uso directo de `localStorage`, `sessionStorage` e `indexedDB`; defensa en profundidad, no garantía) y cabeceras básicas en el servidor web de producción | Implementado; CSP estricta y resto de cabeceras, **previstas** (paso 0.12) |
| Sesión por cookie `httpOnly`/`Secure`/`SameSite` con protección CSRF, sin JWT en `localStorage` | Decidido (`CLAUDE.md` §6); **previsto** (paso 1.2) |
| MFA obligatoria para usuarios locales (D-17) y validación completa de OIDC con Microsoft Entra ID (firma, emisor, audiencia, inquilino, *nonce* y PKCE) | Decidido; **previsto** (pasos 1.2 a 1.4) |
| Datos de salud separados y cifrados; el cuadrante solo muestra «Ausencia» (INV-008) | Decidido; **previsto** (paso 1.14) |
| Secretos fuera del código y del repositorio; los que configure una organización, cifrados en base de datos | Secretos fuera de Git: implementado; cifrado por organización, **previsto** |
| CI en cada pull request: análisis estático de PHP (Larastan, Semgrep) y de TypeScript (CodeQL), escaneo de dependencias (Trivy) y comprobación automática de la documentación contra datos reales y patrones de secretos conocidos (lista no exhaustiva; el control principal es *secret scanning*) | Implementado |
| Acciones de CI fijadas por SHA de commit; *secret scanning* con *push protection* y alertas de dependencias activos en el repositorio | Implementado |

## 6. Datos

- El repositorio **nunca** contiene datos reales ni secretos: ni ficheros, ni commits, ni pull requests, ni issues, ni comentarios. Los datos de prueba son siempre sintéticos (dominios reservados como `example.com` y nombres explícitamente ficticios).
- Si encuentras algo que parezca un dato real o un secreto, **avísalo por el canal privado del apartado 1**, no en público. Borrarlo en un commit nuevo **no basta**: sigue en el historial. Lo primero es revocar y rotar el secreto; el procedimiento está en [`RUNBOOK.md`](RUNBOOK.md).
- Las normas de contribución están en [`CONTRIBUTING.md`](CONTRIBUTING.md).
