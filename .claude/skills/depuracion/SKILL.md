---
name: depuracion
description: Método de diagnóstico y catálogo de fallos característicos de este stack. Úsala ante cualquier error, comportamiento inesperado, test que falla sin motivo aparente o algo que funciona en local pero no en el servidor.
---

# Depuración

## Método

1. **Reproduce antes de tocar nada.** Si no puedes reproducirlo, no sabes si lo has arreglado.
2. **Lee el error entero**, con la traza y el `request_id` que correlaciona logs.
3. **Una hipótesis cada vez.**
4. **Escribe el test que falla** antes del arreglo: es el test de regresión.
5. Si es `sev:media` o superior, **issue** con causa y solución.

Prohibido declarar algo arreglado sin haberlo ejecutado.

## Catálogo de fallos de este stack

### Las horas de un turno salen mal una o dos noches al año
Cambio de hora. Se ha calculado con `time` o con desplazamiento fijo en vez de con la zona IANA de la ubicación, o se ha restado `fin - inicio` en hora local. Skill `tiempo-y-turnos`.

### Un festivo aparece el día anterior o el siguiente
Una fecha civil se guardó o se serializó como instante (medianoche UTC) y el cliente la convirtió a su zona. Las fechas civiles viajan como `YYYY-MM-DD`, sin hora.

### La guardia de una persona se clasifica como regular siendo festivo
Se usó el calendario del branch o del equipo y no el de la **ubicación de la persona** en esa fecha (D-06), o la ubicación tenía otra vigencia.

### La consulta no devuelve nada y los datos existen
El scope de organización o la RLS está filtrando: en jobs, comandos y tareas programadas no hay middleware que fije la organización.

### Permiso denegado incomprensible en un contenedor
**SELinux**: volumen montado sin `:Z`. `ausearch -m avc -ts recent`. **No desactives SELinux.**

### 502 tras recrear un contenedor
IP cacheada. Skill `contenedores-y-red`.

### El worker usa código o configuración vieja
Los workers cargan el código al arrancar: reinícialos tras desplegar o tras reiniciar PostgreSQL.

### El MFA por TOTP rechaza códigos correctos
Desfase de reloj: `chronyc tracking`. En WSL2, el reloj se desajusta tras suspender el equipo: `wsl --shutdown` o `hwclock -s`.

### El inicio de sesión con Entra falla con «invalid nonce» o «state mismatch»
La cookie de sesión no viaja en la redirección (`SameSite=Strict` en el callback, dominio distinto) o hay dos pestañas iniciando sesión a la vez. Skill `entra-id`.

### Un usuario de Entra no recibe su rol
*Overage* de grupos (más de 200): el token no trae `groups` y hay que pedirlos a Graph. O la correspondencia grupo→rol está en otra organización.

### Un texto aparece en castellano estando en otro idioma
Clave sin añadir a los tres ficheros, o el idioma no viajó en el payload del job.

### Funciona en local pero no en el servidor
Por orden: variable de entorno, caché de configuración, SELinux, permisos de fichero, versión del runtime, zona horaria del contenedor (debe ser UTC; la lógica no depende de ella).

### El test pasa solo y falla en conjunto
Estado compartido: base sin limpiar, caché, organización o **reloj congelado** (`Carbon::setTestNow`) filtrándose a otro test.

### Conflicto de puertos o de nombres con plataforma-educativa
Los dos proyectos conviven en el mismo WSL (D-28): contenedores, volúmenes y red con prefijo `horarios-` y puertos propios. Comprueba `podman ps` antes de suponer otra cosa.

### Lentitud repentina
Skill `postgres-rendimiento`: índice que no se usa, N+1 nuevo o exportación pesada.

### Ya te ha pasado antes
Busca el síntoma en `docs/proceso/casos-reales.md` antes de un diagnóstico nuevo, y añade el caso si es nuevo.

## Qué NO hacer

- `sleep` para «arreglar» una carrera.
- Desactivar SELinux, la validación o un test que molesta.
- Ampliar un timeout sin entender por qué se agota.
- `podman system reset` o `migrate:fresh` para salir del paso (denegados en `settings.json`).
