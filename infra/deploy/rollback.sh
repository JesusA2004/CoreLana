#!/usr/bin/env bash
# =============================================================================
# CoreLana — rollback MANUAL del código en un host (symlink al release anterior).
#
#   rollback.sh --rol web|workers|todo [--release <nombre_directorio>]
#
# NO toca la base de datos. Solo es seguro si el esquema actual es compatible con el código
# anterior (garantizado por expand/contract mientras no se haya ejecutado la fase "contract").
# Revertir un cambio de esquema = migración NUEVA hacia adelante, revisada y autorizada.
# =============================================================================
set -Eeuo pipefail

RAIZ="${CORELANA_RAIZ:-/srv/corelana}"
USUARIO_APP="${CORELANA_USUARIO:-corelana}"
PHP="${CORELANA_PHP:-/usr/bin/php}"
FPM_SERVICIO="${CORELANA_FPM_SERVICIO:-php8.4-fpm}"
ROL=""
DESTINO=""

while [[ $# -gt 0 ]]; do
    case "$1" in
        --rol) ROL="$2"; shift 2 ;;
        --release) DESTINO="$RAIZ/releases/$2"; shift 2 ;;
        *) echo "opción desconocida: $1"; exit 1 ;;
    esac
done
[[ "$ROL" =~ ^(web|workers|todo)$ ]] || { echo "--rol web|workers|todo"; exit 1; }

ACTUAL="$(readlink -f "$RAIZ/current")"
if [[ -z "$DESTINO" ]]; then
    DESTINO="$(ls -1dt "$RAIZ"/releases/*/ | sed 's:/$::' | grep -vx "$ACTUAL" | head -n1)"
fi
[[ -d "$DESTINO" ]] || { echo "release destino no existe: $DESTINO"; exit 1; }

echo "rollback: $ACTUAL -> $DESTINO"
ln -sfn "$DESTINO" "$RAIZ/current.tmp"
mv -Tf "$RAIZ/current.tmp" "$RAIZ/current"

if [[ "$ROL" != "workers" ]]; then systemctl reload "$FPM_SERVICIO"; fi
if [[ "$ROL" != "web" ]]; then
    sudo -u "$USUARIO_APP" "$PHP" "$DESTINO/artisan" horizon:terminate 2>/dev/null || true
    sudo -u "$USUARIO_APP" "$PHP" "$DESTINO/artisan" queue:restart
    systemctl restart corelana-outbox corelana-scheduler 2>/dev/null || true
fi
echo "rollback de código completado. Registrar el incidente y la causa."
