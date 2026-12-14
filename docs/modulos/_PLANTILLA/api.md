# <MOD> · API

> **Estado**: PROPUESTO / APROBADO / EN CURSO / IMPLEMENTADO / VERIFICADO (el mismo que `funcional.md`; `doc-precheck` lo busca en los cinco ficheros).

Prefijo: `/api/v1/...`. Respuestas con envoltura común, errores RFC 9457 con `type` como URN y mensaje traducido, fechas civiles `YYYY-MM-DD` e instantes ISO 8601 con desplazamiento.

## Endpoints

### `VERBO /ruta`
- **Permiso**: recurso · acción · ámbito
- **Parámetros**
- **Respuesta 200**
- **Errores**: 400, 401, 403, 404, 409, 422, 429
- **Idempotencia**: sí/no
- **Auditoría**: escritura / lectura sensible / ninguna

## Paginación, filtrado y ordenación
Qué paginación usa cada listado y qué campos admiten filtro y orden.

## Exportaciones
Si aplica: en cola, enlace caducable, permiso `exportar`, auditoría con detalle, mismos filtros que el listado, esquema CSV cerrado y protegido contra inyección de fórmulas.

## Eventos de dominio emitidos
