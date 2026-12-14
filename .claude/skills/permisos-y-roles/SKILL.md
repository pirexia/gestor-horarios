---
name: permisos-y-roles
description: Reglas del sistema de autorización granular con ámbito (organización, branch, equipo, propio). Úsala al crear cualquier endpoint, al definir los permisos de un módulo, al tocar roles o la asignación de roles desde grupos de Entra, y en toda revisión de código que exponga datos.
---

# Permisos y roles

`INV-002` es la segunda invariante más crítica tras el aislamiento. Un fallo aquí expone datos dentro de la propia organización: un gestor viendo el cuadrante de un equipo que no es suyo, un empleado viendo el motivo de la baja de un compañero.

## El modelo: permiso × acción × ámbito

| Dimensión | Valores |
|-----------|---------|
| Recurso | personas, equipos, branches, cuadrantes, guardias, ausencias, teletrabajo, festivos, informes, roles, configuración… |
| Acción | ver, crear, editar, eliminar, publicar, aprobar, exportar, importar, intercambiar |
| Ámbito | `organizacion`, `branch`, `equipo`, `propio` |

Un Gestor de equipo tiene `cuadrante · publicar · equipo`, no `· organizacion`. **El ámbito no es opcional**: omitirlo equivale a conceder acceso total.

**Equipos que cruzan branches** (D-02): el ámbito `equipo` se resuelve por pertenencia al equipo, no por branch. Un Admin de branch ve a la persona de su branch aunque esté en un equipo de otro, pero no al resto de ese equipo.

## Roles predefinidos (§5 del plan, D-15)

Admin de organización, RRHH, Admin de branch, Gestor de equipo, Coordinador de guardias, Empleado, Auditor/DPO y Visualizador. **Son clonables, pero no editables ni borrables** (spec 0.8, DEC-72 y DEC-79; ADR-003): cada organización tiene su copia, un disparador de base de datos la protege y la personalización se hace clonando. El código nunca comprueba el nombre de un rol, siempre el permiso.

## Reglas no negociables

1. **Denegar por defecto.**
2. **Verificación en cada endpoint, en el servidor.** Ocultar un botón no es seguridad.
3. **Sin permisos de denegación** (spec 0.8, DEC-64): los permisos solo suman; el ámbito vive en `role_permissions` y la asignación fija dónde se aplica. El **ancla** `equipo` de la asignación no se admite hasta el paso 1.9 (DEC-71); `role_permissions.scope` sí admite el ámbito `equipo`.
4. **Nadie concede lo que no tiene**: un Admin de branch no puede crear un rol con ámbito `organizacion`.
5. **Datos de salud aparte**: permiso propio (`ausencias.motivo · ver`), solo en RRHH por defecto, con auditoría de lectura (`INV-008`).
6. **Roles personalizados de primera**: toda regla funciona sobre un rol que todavía no existe.
7. **Grupos de Entra → roles** (D-13): la correspondencia se configura por organización; un usuario que sale del grupo pierde el rol en la siguiente sincronización o inicio de sesión. Nunca se concede un rol con ámbito `organizacion` por grupo sin confirmación de un Admin de organización.
8. **Aprobaciones** (D-14): quien solicita no puede aprobar su propia solicitud, aunque tenga el permiso.
9. **Super Admin de plataforma** no es un rol de organización: solo actúa desde el backoffice, con *break-glass* auditado.

## Alias provisionales y regla de rutas (paso 0.10)

- Los alias de *middleware* `permission:` y `module-enabled:` **existen pero deniegan siempre** (403 con cuerpo traducido y sin dato, fallo en cerrado; `App\Support\Modules\Http`): los sustituyen el 1.5 (`permission`, con los resolutores de ámbito) y el 1.1 (`module-enabled`). Una ruta de módulo no puede autorizarse antes; si el 1.1 necesita una, trae su autorización mínima o espera al 1.5.
- **Regla de rutas** (REQ-CORE-907, `ModuleRoutesTest`): toda ruta de módulo lleva `permission:<modulo>.<recurso>.<accion>` con el prefijo del módulo dueño (el del fichero que la registra); si el módulo no es esencial, `module-enabled:<su código>` va **antes**; no se admite `withoutMiddleware`. Solo se exceptúan las rutas `api/_testing/*` de `TestingServiceProvider` (solo en `testing`) y la lista cerrada de públicas de `routes/api.php` (`health`).
- Un módulo no puede importar `App\Http`, así que las rutas generadas usan el alias `organization` (no `ResolveOrganization`).
- El generador no declara permisos. El **segmento de ámbito** de la clave lo valida el 1.5; hoy solo se comprueban el formato y el prefijo.

## Orden de comprobación al leer datos sensibles

**Permiso → ámbito → cupo → fila `read` → datos.** `AuditRecorder::recordRead()` va después de permiso y ámbito (si no, un usuario sin derecho consumiría cupo y dejaría filas) y antes de tocar los atributos. Se deniega sin usuario y con el cupo superado (`429`). Detalle en la skill `auditoria`.

## Errores característicos

- Comprobar el rol en vez del permiso (`if ($user->isTeamManager())`).
- Verificar en el listado y no en el detalle: IDOR clásico.
- Olvidar `exportar`: es la acción que más datos mueve.
- Ignorar el ámbito en las relaciones: puede editar asignaciones, pero ¿de **esa** persona y **ese** equipo?
- Confundir organización con ámbito: que el dato sea de la misma organización no significa que este usuario pueda verlo.
- Un intercambio de guardia que valida al solicitante y no a la otra persona.

## Antes de cerrar un endpoint

- [ ] ¿Verifica permiso, recurso y **ámbito**?
- [ ] ¿El mismo control en listado, detalle, edición, exportación y acciones masivas?
- [ ] ¿Tests de acceso denegado por permiso **y** por ámbito?
- [ ] ¿Comprueba permisos, no roles?
- [ ] ¿Toca el motivo de una ausencia? Permiso separado y auditoría de lectura.
