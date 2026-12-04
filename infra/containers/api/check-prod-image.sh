#!/bin/sh
# Comprueba que un árbol de la imagen de producción no lleva material de pruebas ni secretos (DEC-43, REQ-CORE-050).
# Uso: check-prod-image.sh <raíz de la aplicación>   (en la imagen: /var/www/html). Sale con 1 si encuentra algo.
set -eu

root="${1:?uso: check-prod-image.sh <raíz de la aplicación>}"
fail=0

report() {
    echo "La imagen prod contiene $1 (DEC-43)" >&2
    fail=1
}

for path in tests phpunit.xml phpunit.xml.dist .phpunit.result.cache .phpunit.cache routes/testing.php storage/framework/testing \
    .env vendor/pestphp vendor/phpunit auth.json .git; do
    if [ -e "$root/$path" ] || [ -L "$root/$path" ]; then report "$path"; fi
done

# Cualquier .env.* salvo la plantilla .env.example.
for file in "$root"/.env.*; do
    [ -e "$file" ] || [ -L "$file" ] || continue
    [ "$(basename "$file")" = ".env.example" ] && continue
    report "$(basename "$file")"
done

[ -d "$root/app" ] || { echo "No existe $root/app: la ruta no es una aplicación." >&2; fail=1; }

exit "$fail"
