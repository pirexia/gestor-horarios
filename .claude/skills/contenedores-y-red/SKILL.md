---
name: contenedores-y-red
description: Reglas de red, dependencias y reinicio de contenedores. Úsala al escribir o modificar compose.yaml, unidades Quadlet, configuración de Traefik o nginx, y al preparar cualquier despliegue o reinicio de servicios.
---

# Contenedores, red y dependencias

Estas reglas existen para evitar dos fallos concretos ya sufridos: **no poder reiniciar un servicio sin arrastrar a otro**, y **resolución de nombres rota tras recrear la pila**. Ambos se sufrieron en plataforma-educativa.

**Convivencia** (D-28): esta pila corre en el mismo WSL que plataforma-educativa. Contenedores, volúmenes, red y unidades con prefijo `horarios-`, y **puertos propios** que no choquen (se fijan en el paso 0.3 y se documentan en `SYSADMIN.md`).

Causa común de ambos: un contenedor recibe IP nueva al recrearse, y cualquiera que la haya cacheado al arrancar apunta a un contenedor muerto.

## Regla 1 · El frontend no habla con el backend

La SPA es estática. **No hay `proxy_pass` desde el contenedor del frontend hacia la API.**

Traefik es el único punto de entrada y enruta por camino (desde el paso 0.12, `infra/quadlet/traefik/dinamico.yml`; ADR-005 §7):

```
/api/*  →  contenedor api
/*      →  ficheros estáticos de la SPA
```

Quien llama a la API es el navegador, no el frontend. Sin relación entre ambos contenedores, reiniciar uno no puede afectar al otro.

Si alguien propone un nginx que haga de proxy hacia la API, recházalo y explica por qué.

## Regla 2 · Red externa, nunca destruida

```bash
# Una sola vez, fuera del ciclo de vida de la pila (desarrollo local; en servidores se crea sin escribir ninguna subred ni IP: la red y su direccionamiento son del paso 0.13, ADR-005)
podman network create --subnet 10.89.20.0/24 horarios-net
```

Las unidades Quadlet la referencian **por nombre** (`Network=horarios-net`) y **nunca** mediante una unidad `.network`: Quadlet puede atar las unidades a esa con dependencias fuertes, y `quadlet-lint` (regla Q3) lo prohíbe.

```yaml
networks:
  horarios-net:
    external: true
```

**Prohibido en el servidor:**

```bash
podman compose down        # destruye la red y rompe la resolución
```

**En su lugar:**

```bash
podman compose up -d --no-deps api      # recrea solo la API
podman compose restart api              # reinicio simple
systemctl --user restart horarios-api   # con Quadlet rootless
```

## Regla 3 · `Wants=`, nunca `Requires=`

En unidades Quadlet:

```ini
[Unit]
Description=API de Gestor de Horarios
After=horarios-postgres.service horarios-redis.service
Wants=horarios-postgres.service horarios-redis.service
# NUNCA: Requires= ni BindsTo=
```

| Directiva | Efecto |
|-----------|--------|
| `After=` | Ordena el arranque. Correcto. |
| `Wants=` | Preferencia sin propagar paradas. Correcto. |
| `Requires=` | Arrastra reinicios y paradas. **Es el origen del acoplamiento.** |
| `BindsTo=` | Aún más estricto. Nunca. |

La resiliencia se logra con **reintentos**, no con dependencias rígidas: si la API arranca antes que PostgreSQL, reintenta con espera exponencial en lugar de fallar.

## Regla 4 · Nunca cachear una IP

- Referencias entre servicios **solo por nombre de servicio**.
- **Ninguna IP de contenedor** en configuración, variables de entorno ni `.env`.
- **Traefik con configuración en fichero y sin acceso al *socket* de Podman** (ADR-005 §7, regla T1 de `quadlet-lint`): los destinos van por nombre (`http://horarios-api:8000`, `http://horarios-web:8080`) y se resuelven en cada conexión, así que recrear un contenedor no exige reiniciar nada más. **Nunca** un proveedor `docker`/`podman` ni el *socket* montado: equivale a controlar todos los contenedores del usuario.
- Ojo con los procesos de larga vida: los workers de colas mantienen conexiones abiertas a base de datos. Si PostgreSQL se reinicia, hay que reiniciar los workers. Es un reinicio consciente, no un acoplamiento.

## Regla 5 · Chequeos de salud en todo servicio

```ini
[Container]
# Sin `curl` en la imagen de la API (H-08): la sonda usa PHP. La de la web usa `wget` contra 127.0.0.1 (nginx solo escucha en IPv4).
HealthCmd=php -r "exit(@file_get_contents('http://localhost:8000/api/health') === false ? 1 : 0);"
HealthInterval=10s
HealthRetries=6
HealthStartPeriod=30s
Notify=healthy
```

`127.0.0.1` solo se admite dentro de un `HealthCmd` (ADR-005 §4; regla Q2): en ningún otro sitio se escribe una IP.

Un servicio está arrancado cuando su chequeo pasa, no cuando el proceso existe. Traefik solo debe enviar tráfico a contenedores sanos.

## Regla 6 · Reinicio de la API sin corte

Objetivo: **dos réplicas** del contenedor de API tras Traefik, recreadas de una en una; mientras una se reinicia, la otra atiende. **En el paso 0.12 hay una sola réplica** y el corte breve del reinicio se asume y se documenta (ADR-005 §3, OPEN-12-13 A, R-08); la segunda réplica es del paso 0.13.

## Antes de dar por buena una configuración

- [ ] ¿Hay algún `proxy_pass` o `upstream` apuntando a otro contenedor?
- [ ] ¿Aparece alguna IP escrita a mano?
- [ ] ¿Hay `Requires=` o `BindsTo=` entre servicios de aplicación?
- [ ] ¿La red está declarada como externa?
- [ ] ¿Algún script o runbook usa `compose down`?
- [ ] ¿Todos los servicios tienen chequeo de salud?
- [ ] ¿La aplicación reintenta si su base de datos no está lista?

## Lo que impone `quadlet-lint` (ADR-005)

Reglas Q1 a Q10 más INV, H1, S1, P1, C1, T1 y W1 de `infra/quadlet/lint/quadlet-lint.sh`, cada una con control positivo: `Wants=`+`After=`; sin IP; red por nombre; salud; sin `Privileged`, `PodmanArgs`, `ExecStartPre`, `Network=host` ni *socket*; imágenes por digest y sin `AutoUpdate=`; **secretos exactos por unidad** (matriz de `SYSADMIN.md` §6.2); sin valores secretos; sin `compose down`; **ningún puerto publicado**; `NoNewPrivileges` y `DropCapability=ALL`; valores de seguridad fijos en la unidad; caché de arranque en `tmpfs`. Las unidades de un solo uso (`horarios-migrate`, `horarios-roles-sync`) **no usan `sh -c` ni encadenan órdenes**: la guarda de despliegue clasifica por la orden. Una unidad nueva, un secreto nuevo o una cola nueva tocan `quadlet-lint`, el humo de despliegue y el ADR-005.

## Prueba obligatoria antes de cada despliegue

Con la pila arrancada (en CI las dos primeras las cubre el humo de despliegue con Podman, **sin systemd**; en un servidor se ejecutan a mano con `systemctl`, y eso es del paso 0.13):

1. `systemctl --user restart horarios-api` → el frontend **sigue sirviendo** y la API vuelve sola.
2. `systemctl --user restart horarios-postgres` → la API reconecta sin intervención manual.
3. Recrear el contenedor de la API → Traefik sigue enrutando por nombre sin reiniciar nada más.

Tras reiniciar PostgreSQL, **worker y planificador no reconectan solos**: se reinician a mano (reinicio consciente, no acoplamiento).

Si alguna de las tres falla, la configuración está mal y no se despliega.

## Runtime de los guiones

`podman` es el runtime de referencia. Los guiones de desarrollo, E2E y CI invocan `"$CONTAINER_RUNTIME"` (`podman` por defecto) a través de una librería común, `infra/lib/container-runtime.sh`, que **se creó en el paso 0.12** (no en el 0.4) y cuyo primer consumidor es `infra/smoke/humo-despliegue.sh`. Quadlet y los guiones de producción (`horarios-consola.sh`) **no la leen**: usan `podman` a secas.
