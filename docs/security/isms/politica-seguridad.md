# Política de seguridad de la información del servicio

> **Estado**: BORRADOR · Última revisión: 2026-12-14 (paso 0.11, entrega 5; REQ-CORE-927).
>
> **BORRADOR SIN VALOR JURÍDICO** · Pendiente de validación del DPO (D-35).
>
> Esta política es la del **servicio** Gestor de Horarios y se integra en la de la empresa. Su aprobación por la dirección y su difusión se registran fuera de Git (EV-019 del [índice de evidencias](../../cumplimiento/indice-evidencias.md)).

## 1. Objetivos

1. **Confidencialidad**: cada organización ve solo sus datos, y dentro de ella cada persona solo lo que su permiso y su ámbito le conceden. Los datos de salud y retributivos tienen una protección reforzada.
2. **Integridad**: los cuadrantes, guardias, intervenciones y compensaciones que alimentan la nómina y los derechos laborales no cambian sin dejar rastro, y un cuadrante publicado no se edita en silencio (INV-005).
3. **Disponibilidad**: el servicio se recupera dentro de los objetivos decididos (RTO 4 h y RPO 1 h, D-23; ver el [plan de continuidad](continuidad-bcp.md)).
4. **Privacidad**: se trata el mínimo de datos personales necesario, como describe el [RAT](../../../PRIVACY.md).
5. **Cumplimiento**: las obligaciones del §7 del plan son trazables a un mecanismo y a una verificación ([matriz de normas](../../cumplimiento/matriz-normas.md)).
6. **Repositorio público seguro**: nada que sirva para atacar el servicio ni ningún dato real entra en Git (D-04, `CLAUDE.md` §4).

La forma de medir el grado de cumplimiento de estos objetivos (indicadores y umbrales) la fija la empresa en la versión aprobada, fuera de Git.

## 2. Principios ya decididos

Cada principio remite a la decisión que lo fija; esta política no los repite en detalle. El estado de cada mecanismo (implementado o pendiente de su paso) está en la [matriz de normas](../../cumplimiento/matriz-normas.md).

| Principio | Fuente |
|-----------|--------|
| **Mínimo privilegio y ámbitos**: permisos granulares con ámbito (`organizacion`, `branch`, `equipo`, `propio`), denegación por defecto y verificación en cada endpoint, en el servidor; se comprueban permisos, nunca roles | INV-002; plan §5; CMP-001 |
| **Aislamiento por organización** a nivel de base de datos (RLS como barrera primaria), del modelo y de la caché, que falla en cerrado | INV-001; [ADR-002](../../adr/ADR-002-aislamiento-por-organizacion.md); [ADR-003](../../adr/ADR-003-modelo-de-datos-nucleo.md) |
| **Autenticación robusta**: MFA obligatoria para usuarios locales; Entra ID por OIDC con validación completa; sesión por cookie protegida con CSRF, nunca JWT en el navegador | D-17; `CLAUDE.md` §6; CMP-002 |
| **Trazabilidad**: auditoría de escrituras y de lecturas sensibles, de solo anexar y en la misma transacción | INV-003; [ADR-004](../../adr/ADR-004-auditoria-transversal.md); CMP-003 |
| **Datos de salud separados y cifrados**; el cuadrante solo muestra «Ausencia»; sin adjuntos en el MVP | INV-008; D-22; CMP-034 |
| **Cifrado de secretos**: fuera del código; los que configura una organización, cifrados en la base de datos | `CLAUDE.md` §6; D-33 |
| **Separación de entornos sin datos reales**: desarrollo, CI y staging solo con datos sintéticos; Entra real solo desde staging | Plan §11; D-32; CMP-007 |
| **Gestión de cambios por PR y CI**: todo cambio entra por PR a `develop` con checks requeridos y *squash*; promociones por avance rápido; revisiones obligatorias según el paso | `CLAUDE.md` §3 y §8; D-39; CMP-008 |
| **Dependencias justificadas**: ninguna sin justificar su mantenimiento, licencia y publicaciones, y envuelta tras una interfaz propia; acciones de CI fijadas por SHA; escaneo continuo | `CLAUDE.md` §1; CMP-005, CMP-017 |
| **Sin código cargado en tiempo de ejecución**: los módulos se compilan en el monolito y se activan por organización | Plan §3 y §6 |
| **Datos personales fuera de los registros**: los registros de aplicación solo llevan identificadores | Plan §7.3; CMP-039 |
| **Notificación responsable**: las vulnerabilidades se notifican por un canal privado | [`SECURITY.md`](../../../SECURITY.md) |

## 3. Responsabilidades

Siempre **por rol**, nunca por nombre. La asignación de personas concretas a cada rol se hace en la versión aprobada, fuera de Git.

| Rol | Responsabilidades en el ISMS del servicio |
|-----|-------------------------------------------|
| **Dirección** | Aprueba esta política y los criterios de aceptación del riesgo; acepta los riesgos residuales; asigna recursos; decide sobre la comercialización (D-38) |
| **DPO** | Valida el RAT, la EIPD y los textos legales (D-28, D-35); evalúa si un incidente es una violación de seguridad de datos personales y decide su notificación; responde a las preguntas jurídicas abiertas del expediente |
| **Mantenedor del proyecto** | Mantiene el código, el CI y este expediente; aplica la gestión de cambios; coordina la respuesta técnica a incidentes; registra las evidencias |
| **Responsable de sistemas** (desde el despliegue, pasos 0.12 y 0.13) | Opera la infraestructura de staging y producción, las copias y su restauración, y la monitorización |
| **Asesoría laboral** | Valida los perfiles laborales y las cifras marcadas [PVJ] (D-31) |
| **Agentes de desarrollo y revisores** | Aplican `CLAUDE.md`; las revisiones obligatorias de seguridad, base de datos, cumplimiento laboral y documentación (`CLAUDE.md` §8) son parte del control de cambios, no lo sustituyen |
| **Personas usuarias** | Protegen sus credenciales y su segundo factor, y notifican cualquier anomalía por el canal que fije la empresa |

## 4. Cumplimiento y excepciones

- Un incumplimiento de esta política se trata como incidencia con la severidad de `CLAUDE.md` §7 y, si afecta a la seguridad, con la [respuesta a incidentes](respuesta-incidentes.md).
- Una excepción a un principio se registra como decisión (D-xx en el plan o ADR) con su riesgo y su responsable; nunca de forma implícita (`CLAUDE.md` §0).

## 5. Revisión

Se revisa con el ciclo del [`README.md`](README.md) de esta carpeta: al cierre de cada fase, tras un incidente grave y, como mínimo, antes de producción (paso 1.20).
