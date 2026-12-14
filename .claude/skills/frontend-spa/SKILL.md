---
name: frontend-spa
description: Reglas del frontend Vue 3 en apps/web. Úsala ante CUALQUIER cambio bajo apps/web (vistas .vue, componentes, vistas de cuadrante y calendario, rutas, shell.ts, navigation/modules.ts, locales/*.json, apiFetch, DataTable, tests Vitest, E2E Playwright, accesibilidad, textos visibles), aunque el usuario no lo pida ni mencione el frontend.
---

# Frontend SPA (`apps/web`)

La SPA es un cliente más de la API. Vue 3 + TypeScript + Vite, Tailwind 4, **shadcn-vue** (Reka UI) y **TanStack Table**. No es lugar para reglas de negocio ni de seguridad: **la UI orienta, el servidor decide**. Las validaciones de cuadrante (horas, cupos, descansos, cobertura) las calcula el servidor; la UI pinta sus avisos.

## Estructura de un módulo web

| Pieza | Para qué |
|-------|----------|
| `src/modules/<modulo>/shell.ts` | Rutas, `meta.permissions`, entradas de menú y bloques del panel |
| `locales/{es-ES,en,pt-PT}.json` | Textos del módulo, con prefijo propio (`sched.*`, `oncall.*`) |
| `api/` | Llamadas a la API; superficie pública (`index.ts`) |
| `types/` | Tipos públicos |
| `views/`, `components/`, `composables/` | Interior privado, cada vista con su `*.spec.ts` |

La regla de frontera y de registro **ya existe** en `apps/web/scripts/module-rules.mjs` (probada en `module-rules.spec.ts`, REQ-CORE-912 y 913): **de otro módulo solo se importa `api/`, `types/` o `shell`** (`INV-007`), y todo `src/modules/<m>` tiene `shell.ts` registrado en `src/navigation/modules.ts` y `locales/<idioma>.json` en cada idioma del registro web. Límite conocido: no ve `import.meta.glob`, `require` ni alias distintos de `@/`. `make:module` **no genera nada en la web**: el esqueleto y la carga de los `locales` de módulo en `src/i18n` son del paso 1.7. Módulo nuevo: skill `modulo-nuevo`.

## Reglas no negociables

1. **shadcn-vue es el único sistema de componentes.** Prohibido mezclar otra librería. Tablas con `@/data-table` (TanStack Table). Solo tokens semánticos, nunca colores sueltos.
2. **Sesión por cookie `httpOnly` + CSRF.** Todo pasa por `apiFetch` (`credentials: 'include'`, `X-XSRF-TOKEN` en escrituras). **Prohibido** JWT o token en `localStorage` y `fetch` directo.
3. **`INV-009`: ningún literal visible.** Todo por `vue-i18n`, en los tres `locales`, incluidos `aria-label`, `title`, `placeholder`, `alt` y `document.title`. `npm run lint:i18n`.
4. **`INV-002`: la UI oculta, el servidor decide.** Acción visible si el permiso está en `/me.permissions`, nunca por rol. Respeta un `403`/`404` aunque `/me` diga otra cosa (ámbito, deny).
5. **Validación en cliente solo como ayuda** (`INV-010`). Errores con el `message` traducido del servidor; un `429` muestra `Retry-After`.
6. **Datos de personas no se persisten en el navegador**: nada en `localStorage`, `sessionStorage`, IndexedDB, URL ni `document.title`. Rutas con `public_id`. Las preferencias de vista (semana/mes, filtros) sí pueden guardarse, sin datos personales.
7. **Lecturas auditadas bajo demanda**: un `GET` que deja fila `read` (motivo de ausencia) solo por acción explícita, nunca al montar ni por sondeo.
8. **«Ausencia», no el motivo** (`INV-008`): la vista de cuadrante muestra el motivo solo si el endpoint lo devuelve, y solo lo devuelve a RRHH.

## Tiempo en pantalla

- Fechas civiles (`YYYY-MM-DD`) se pintan **sin convertir de zona**: el 25 de diciembre es el 25 en Lisboa y en Madrid.
- Instantes (inicio y fin de turno) se pintan en la **zona de la ubicación del turno**; si difiere de la del usuario, se indica la zona (p. ej. «08:00 WET»).
- La noche del cambio de hora, un turno puede durar 9 u 11 horas: la duración la da el servidor, la UI no la recalcula.
- Semana que empieza en lunes (es-ES, pt-PT); formato con `Intl.DateTimeFormat`, nunca a mano.

## Accesibilidad (WCAG 2.2 AA)

Lo que más se omite, y en un cuadrante más: **estado nunca solo por color** (teletrabajo, guardia, ausencia, festivo llevan texto o icono además de color); la rejilla del cuadrante es navegable con teclado y anunciable (tabla con cabeceras de fila y columna, no `div`s); iconos decorativos con `aria-hidden`; foco atrapado en diálogos y devuelto al cerrar; objetivos ≥ 24×24 px; error junto al campo con `aria-describedby`; mensajes en región *live*; usable a 320 px (el cuadrante mensual pasa a vista de lista); `prefers-reduced-motion`.

## Tests

- **Vitest**: `*.spec.ts` junto a cada vista, componente y `api/`, con el ID del requisito (`INV-015`) y el caso de acceso denegado.
- **E2E con API simulada** (`npm run test:e2e`): la SPA aislada; no prueba el contrato con la API.
- **E2E contra la API real** (`npm run test:e2e:real`): organización sintética y simulador OIDC; skill `espera-e2e`. Datos solo sintéticos (`@example.com`).
- No declares una pantalla terminada sin `lint`, `lint:i18n`, `vue-tsc` y Vitest ejecutados.

## Antes de cerrar un cambio en `apps/web`

- [ ] ¿Todo texto visible en los tres `locales` y `lint:i18n` limpio?
- [ ] ¿Acciones por permisos de `/me`, no por roles?
- [ ] ¿Solo `apiFetch`, sin token ni datos de personas persistidos?
- [ ] ¿Solo shadcn-vue y tokens semánticos? ¿Estado no solo por color?
- [ ] ¿Fechas civiles sin conversión e instantes con su zona?
- [ ] ¿Teclado, foco, contraste y 320 px comprobados?
- [ ] ¿`*.spec.ts` y E2E real (o dicho que no se hizo)?
