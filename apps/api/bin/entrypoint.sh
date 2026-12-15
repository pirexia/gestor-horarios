#!/bin/sh
# Punto de entrada de la imagen `prod` de la API (spec 0.12 §6.6, REQ-CORE-931, 932 y 934; OPEN-12-06 A).
#
# Se ejecuta al arrancar CADA contenedor de la API (HTTP, worker, planificador y migraciones), antes del proceso principal:
#   1. `deployment:guard`: la guarda de entorno de despliegue con la orden que va a arrancar. Si falla, el contenedor no arranca.
#   2. `optimize` (incluye `modules:cache`, ADR-001): escribe las cachés en `bootstrap/cache/` DENTRO del contenedor, nunca
#      en la imagen (una caché de configuración hornea valores de entorno y secretos, OPEN-12-06 C, rechazada). Si falla, el
#      contenedor no arranca.
#   3. `exec "$@"`: el proceso principal pasa a ser el PID 1 (recibe las señales).
# `set -e` hace que cualquier fallo anterior termine el script con código distinto de cero sin ejecutar nada más.
set -eu

[ "$#" -gt 0 ] || { echo "entrypoint.sh: falta la orden que debe arrancar el contenedor." >&2; exit 64; }

php artisan deployment:guard -- "$@"
php artisan optimize

exec "$@"
