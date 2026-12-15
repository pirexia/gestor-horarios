#!/bin/sh
# Comprueba que el árbol estático de la imagen web de producción no lleva fuentes ni secretos (REQ-CORE-938, H-03).
# Uso: check-prod-image.sh <raíz servida>   (en la imagen: /usr/share/nginx/html). Sale con 1 si encuentra algo.
# POSIX puro: la imagen nginx no tiene Node.
set -eu

root="${1:?uso: check-prod-image.sh <raíz servida>}"
fail=0

report() {
    echo "La imagen web prod contiene $1 (REQ-CORE-938)" >&2
    fail=1
}

[ -f "$root/index.html" ] || { echo "No existe $root/index.html: la ruta no es una web construida." >&2; fail=1; }

for path in node_modules src e2e package.json package-lock.json vite.config.ts tsconfig.json playwright.config.ts .git; do
    if [ -e "$root/$path" ] || [ -L "$root/$path" ]; then report "$path"; fi
done

# En cualquier profundidad: node_modules, .env*, mapas de fuentes y fuentes de la SPA.
found="$(find "$root" \( -name node_modules -o -name '.env' -o -name '.env.*' -o -name '*.map' -o -name '*.vue' -o -name '*.ts' -o -name '.git' \) -print 2>/dev/null || true)"
if [ -n "$found" ]; then
    printf '%s\n' "$found" | while IFS= read -r file; do
        echo "La imagen web prod contiene ${file#"$root"/} (REQ-CORE-938)" >&2
    done
    fail=1
fi

exit "$fail"
