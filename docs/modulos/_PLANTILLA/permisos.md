# <MOD> · Permisos

> **Estado**: PROPUESTO / APROBADO / EN CURSO / IMPLEMENTADO / VERIFICADO (el mismo que `funcional.md`; `doc-precheck` lo busca en los cinco ficheros).

## Permisos que declara el módulo
Por cada uno: `code`, recurso, acción, `applicable_scopes` (`organizacion`, `branch`, `equipo`, `propio`; siempre explícito) y clave de traducción del recurso en es-ES, en y pt-PT.

## Resolución del ámbito
Por recurso con ámbito restringido: qué clase lo resuelve y con qué consulta. Recuerda que un equipo puede abarcar varios branches.

## Matriz recurso × acción × ámbito

| Recurso | ver | crear | editar | eliminar | publicar | aprobar | exportar | importar | intercambiar |
|---------|-----|-------|--------|----------|----------|---------|----------|----------|--------------|
| | | | | | | | | | |

## Asignación en los roles predefinidos

| Rol | Permisos | Ámbito |
|-----|----------|--------|
| Admin de organización | | |
| RRHH | | |
| Admin de branch | | |
| Gestor de equipo | | |
| Coordinador de guardias | | |
| Empleado | | |
| Auditor/DPO | | |
| Visualizador | | |

## Datos de salud
¿El módulo expone el motivo de una ausencia? Si sí: permiso separado, solo RRHH por defecto, auditoría de lectura.

## Grupos de Entra
¿Algún permiso de este módulo no debe concederse nunca por correspondencia de grupo?
