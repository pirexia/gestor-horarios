# <MOD> · <Nombre del módulo> · Funcional

| Campo | Valor |
|-------|-------|
| Código | `<MOD>` |
| Fase | 1 / 2 / 3 (§6 del plan) |
| Depende de | Códigos de módulo (`depends_on`) |
| Esencial | `true` solo si el producto no funciona sin él (un esencial no depende de uno no esencial) |
| Estado | PROPUESTO / APROBADO / EN CURSO / IMPLEMENTADO / VERIFICADO |
| **Clasificación del paso** | **crítico / ordinario**. Es **crítico** si toca: RLS, `GRANT` o una tabla nueva; un endpoint, política, permiso o resolutor de ámbito; autenticación, sesión o Entra ID; datos de salud o el motivo de una ausencia; cálculo de horas, descansos o compensación de guardias; exportación para la nómina; datos que cruzan organizaciones. **En caso de duda, crítico** (fuente: `.claude/agents/spec-writer.md`) |
| Revisores obligatorios | `security-reviewer` (si crítico) · `db-reviewer` (si hay migraciones) · `labor-reviewer` (si SCHED, ONCALL, TELE, ABS o CAL) · `doc-reviewer` |

> **Alta del módulo**: la parte de API se genera con `php artisan make:module <CÓDIGO> --name=… --phase=… [--depends-on=…] [--essential] [--entity=… --table=… --alias=…]` (contenedor `tools`; skill `modulo-nuevo`). El generador no crea esta documentación, ni permisos, ni rutas, ni la parte web: se completan a mano.

## Alcance
Qué entra y, sobre todo, **qué no entra**.

## Roles implicados
De los 8 predefinidos (§5 del plan) y qué hace cada uno aquí.

## Flujos principales
Un apartado por flujo, con pasos numerados.

## Reglas de negocio
Numeradas (`RN-<MOD>-NN`) y verificables. Las laborales citan su fuente y su perfil de país, o se marcan [PVJ].

## Tiempo (skill `tiempo-y-turnos`)
Qué es fecha civil, qué es instante y qué es hora de pared; zona que manda; a qué fecha pertenece un turno que cruza medianoche; qué ocurre en el cambio de hora. Si el módulo no maneja tiempo, «no aplica».

## Casos límite y errores

## Interacción con otros módulos
Eventos que emite y consume, e interfaces públicas que usa. Nunca dependencias directas de código (`INV-007`).

## Comportamiento con el módulo desactivado
Qué desaparece de la interfaz y qué responde la API.

## Interfaz (`shell.ts`)
Rutas con `meta.permissions`, entradas de navegación y bloques del panel.

## Criterios de aceptación
- `REQ-<MOD>-NNN` — *Dado* … *cuando* … *entonces* …
- **Ámbito**: con el permiso solo sobre su equipo o branch, el listado solo muestra lo suyo y el detalle de un recurso ajeno responde como si no existiera.
- **Aislamiento** (`INV-001`): con dos organizaciones equivalentes, ningún endpoint devuelve, modifica ni cuenta datos de la otra.
- **E2E real**: ver el apartado siguiente.

## Cumplimiento
Filas `CMP-NNN` de `docs/cumplimiento/matriz-normas.md` que el módulo implementa (al cerrar el paso pasan a `implementado` o `verificado`) y las cuestiones [PVJ] que le afectan (`docs/cumplimiento/preguntas-abiertas.md`). Si no aplica, dilo.

## E2E real
Flujo principal cubierto contra la API real (Playwright, organización sintética, simulador OIDC), cómo se demuestra en rojo con la función rota y en qué fichero vive (`CLAUDE.md` §2, INV-015). Un requisito puramente documental, sin flujo de usuario y con comprobación automática con control positivo, queda exento (D-52).

## Preguntas abiertas
Sin resolver por cuenta propia.
