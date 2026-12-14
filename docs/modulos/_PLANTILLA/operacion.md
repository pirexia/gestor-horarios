# <MOD> · Operación

> **Estado**: PROPUESTO / APROBADO / EN CURSO / IMPLEMENTADO / VERIFICADO (el mismo que `funcional.md`; `doc-precheck` lo busca en los cinco ficheros).

## Variables de entorno

## Servicios externos
Y qué ocurre si no responden (tiempo de espera, reintentos, degradación visible).

## Registro de módulo y permisos en el despliegue
Qué cambia este módulo en la sincronización del catálogo de módulos y permisos, y qué hacer si aborta.

## Colas, jobs y tareas programadas
Cola, `timeout`, idempotencia, zona horaria con la que se programa cada tarea.

## Métricas, eventos de auditoría y alertas

## Problemas conocidos y diagnóstico

## Copias de seguridad y restauración
Datos que no deben reaparecer tras restaurar (suprimidos), y qué se reconstruye.

## Reversión
Cómo se revierte la entrega del módulo (migraciones `down`, configuración, caché de módulos) y cómo se ha probado. Toda entrega lleva su reversión probada (`CLAUDE.md` §10).
