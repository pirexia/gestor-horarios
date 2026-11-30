---
name: espera-e2e
description: Ejecuta el E2E real contra la API (Playwright, `npm run test:e2e:real`) en segundo plano, sin agente, y devuelve un resumen corto y fiable (suites, pasadas, falladas, primeros errores). Úsala SIEMPRE que haya que lanzar el E2E real de un PR o de un paso, en lugar de delegarlo en `verificador` solo para ejecutar un comando; `verificador` o `implementer` entran solo si hay que diagnosticar un fallo. No para pruebas con mocks (Vitest).
---

# Ejecutar el E2E real y esperar el resultado

**Por qué una skill**: en plataforma-educativa, delegar el E2E en un agente costaba 27 000-48 000 tokens por ejecución para devolver diez líneas. Lanzar el script en segundo plano y resumir cuesta del orden de mil. El agente solo hace falta si algo falla.

> El script `test:e2e:real` se crea en la fase 0 (pasos 0.5 y 0.6). Crea una organización sintética, ejecuta Playwright y la purga al terminar, también si falla. Entra ID se simula con el simulador OIDC (D-32); el E2E contra un Entra real de pruebas es aparte y solo en staging.

## Antes de lanzar

1. **Una sola ejecución a la vez**: todos los E2E comparten la pila de desarrollo y el contenedor de la API monta el **checkout principal**. No cambies de rama ni toques ficheros mientras corre.
2. Checkout en la rama del PR con el árbol limpio (`git status --short` vacío).
3. Pila arriba: `podman ps --format '{{.Names}} {{.Status}}'` con `horarios-postgres`, `horarios-redis`, `horarios-api` y el simulador OIDC en `healthy`. Si no, `podman compose` según `SYSADMIN.md`.
4. Alcance: la verificación final de un PR es la suite **completa**. `E2E_ONLY=<suite>` solo sirve para iterar.
5. **Reloj**: las suites de cuadrantes y guardias fijan su fecha con la variable que defina el script (p. ej. una semana con cambio de hora), nunca con la fecha real del día.

## Lanzar (una orden, en segundo plano)

Con `run_in_background: true`, sin `sleep` en primer plano ni sondeo:

```bash
cd apps/web
LOG=<scratchpad>/e2e-real-$(date +%H%M%S).log
npm run test:e2e:real > "$LOG" 2>&1; echo "EXIT=$?" >> "$LOG"
echo "== resumen =="; grep -E "^\s+[0-9]+ (passed|failed|skipped|flaky)|EXIT" "$LOG"
echo "== fallos =="; grep -E "^\s+[0-9]+\) |Error:|Expected|Received|Timeout" "$LOG" | head -20
```

## Interpretar

- **Verde**: `EXIT=0` y `0 failed`. Anota cifras reales por suite.
- **Fallo de entorno** (pila caída, puerto ocupado, simulador OIDC sin arrancar, choque con plataforma-educativa): lo arregla la sesión y se **reintenta**. Un reintento que pasa solo tras tocar el entorno se cuenta y se dice.
- **Fallo de código**: no lo arregles aquí. Reencarga a `implementer` **solo el fallo**, con el error literal, y relanza la suite completa al terminar.
- **Intermitente**: no es verde; issue con el log.
- **Parcial no es verde**: si faltó una suite del alcance, dilo.

## Al terminar

1. Deja el checkout como estaba, con el árbol limpio.
2. Anota en el informe del paso y en `memory.md` **qué se probó y qué no** (p. ej. Entra real, Teams real, SMTP real).
3. Si el cambio altera un comportamiento visible y **no hay spec que lo ejercite**, el E2E verde no lo prueba: falta el spec (`INV-015`).
