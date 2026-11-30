---
name: cierre-de-sesion
description: Protocolo de arranque y cierre de sesión de trabajo. Úsala al empezar cualquier sesión, cuando la cuota se esté agotando, y antes de terminar.
---

# Protocolo de sesión

La cuota de uso es limitada y el trabajo puede cortarse sin aviso. **El estado debe estar siempre guardado**, no solo al final.

## Arranque y trabajo en curso

Están en `CLAUDE.md` §2, que se carga siempre; no se repiten aquí para que no diverjan. Esta skill aporta el cierre por cuota y el reparto del cierre.

## Cierre por límite de cuota

No hay herramienta que consulte la cuota consumida ni la hora de reset. La señal es un aviso de sistema inyectado en la conversación (del tipo *"Usage limit approaching…"*). La hora de reset la muestra la aplicación cliente al usuario, pero **no llega al modelo**: no la supongas ni la calcules.

En cuanto aparezca el aviso, sin esperar a que el usuario lo pida:

1. Termina el paso atómico en curso (commit o revisión). No empieces uno nuevo.
2. Haz el cierre completo de «Al cerrar».
3. **Programa la vuelta con `ScheduleWakeup`**, si está disponible:
   - Pregunta al usuario la hora de reset, salvo que ya te la haya dado.
   - Máximo 1 hora por llamada: si el reset queda más lejos, encadena avisos de una hora hasta alcanzarla.
   - El `prompt` del aviso debe bastar para retomar sin releer nada: paso en curso, rama y siguiente subpaso.
4. Avisa al usuario de que has cerrado por cuota y de cuándo volverás.

## Al cerrar

**Reparto**: la verificación la ejecuta `verificador` y los trámites de Git y GitHub (push, PR, borrado de la rama mezclada), `janitor`. `memory.md` y `PLAN-IMPLEMENTACION.md` los escribe **siempre la sesión principal**: recogen decisiones y estado, y un error ahí se arrastra. Si lanzar el subagente cuesta más que hacerlo, se hace directamente.

1. Commit y push de todo lo funcional, en una rama de trabajo (nunca en `main`, `staging` ni `develop`).
2. `memory.md`: qué se completó, qué queda a medias y en qué punto exacto, **siguiente paso concreto** (que se pueda retomar sin recordar nada), decisiones tomadas y problemas abiertos.
3. Progreso marcado en `PLAN-IMPLEMENTACION.md` §12.
4. Repositorio compilable y con tests en verde.
5. PR de Renovate abiertos revisados y anotados en `memory.md`.

`memory.md` debe ser corto: por encima de ~150 líneas, lo antiguo se archiva en `docs/historial/`.
