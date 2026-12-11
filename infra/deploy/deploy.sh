#!/usr/bin/env bash
# =============================================================================
# CoreLana — despliegue sin caída en UN host (releases + symlink atómico).
#
#   deploy.sh --artefacto /tmp/corelana-<sha>.tar.gz --rol web|workers|todo [--migrar]
#
# Estructura:
#   /srv/corelana/releases/<AAAAMMDDHHMMSS>-<sha>/   código inmutable (vendor + public/build incluidos)
#   /srv/corelana/shared/.env                         configuración del entorno (fuera del repo)
#   /srv/corelana/shared/storage/                     storage persistente (logs locales, framework)
#   /srv/corelana/current -> releases/<...>           symlink atómico
#
# El artefacto lo construye CI UNA vez (composer install --no-dev -o, npm ci && npm run build)
# y se copia idéntico a todos los hosts. Nunca se compila en producción.
#
# Migraciones: SOLO con --migrar y SOLO si existe /etc/corelana/host-migraciones (marca del
# host designado). Se ejecutan con `migrate --isolated` (lock en caché Redis compartida) ANTES
# de cambiar el symlink: por la política expand/contract (docs/runbooks/despliegue-y-migraciones.md)
# el código anterior sigue funcionando con el esquema nuevo.
#
# Rollback automático: si la verificación de salud falla se regresa el symlink al release
# anterior. La base de datos NUNCA se revierte automáticamente.
# =============================================================================
set -Eeuo pipefail

RAIZ="${CORELANA_RAIZ:-/srv/corelana}"
USUARIO_APP="${CORELANA_USUARIO:-corelana}"
PHP="${CORELANA_PHP:-/usr/bin/php}"
FPM_SERVICIO="${CORELANA_FPM_SERVICIO:-php8.4-fpm}"
URL_SALUD="${CORELANA_URL_SALUD:-http://127.0.0.1}"
HOST_CABECERA="${CORELANA_HOST_CABECERA:-corelana.interno}"
RUTA_LISTO="${CORELANA_RUTA_LISTO:-/listo}"      # usar /up mientras /listo no exista
CONSERVAR_RELEASES="${CORELANA_CONSERVAR_RELEASES:-5}"
MARCA_MIGRADOR="/etc/corelana/host-migraciones"
ENTORNO_MIGRACIONES="/etc/corelana/entorno-migraciones"   # DB_HOST=primario:5432, DB_USERNAME=corelana_migraciones, DB_PGBOUNCER=false

ARTEFACTO=""
ROL=""
MIGRAR=0

log() { printf '[%s] [deploy] %s\n' "$(date -u +%FT%TZ)" "$*"; }
fallar() { log "ERROR: $*"; exit 1; }

while [[ $# -gt 0 ]]; do
    case "$1" in
        --artefacto) ARTEFACTO="$2"; shift 2 ;;
        --rol) ROL="$2"; shift 2 ;;
        --migrar) MIGRAR=1; shift ;;
        *) fallar "opción desconocida: $1" ;;
    esac
done

[[ -f "$ARTEFACTO" ]] || fallar "artefacto no encontrado: $ARTEFACTO"
[[ "$ROL" =~ ^(web|workers|todo)$ ]] || fallar "--rol debe ser web|workers|todo"
[[ -f "$RAIZ/shared/.env" ]] || fallar "falta $RAIZ/shared/.env"

como_app() { sudo -u "$USUARIO_APP" -H "$@"; }
artisan() { como_app "$PHP" "$1/artisan" "${@:2}" --no-interaction; }

# Lock local: un despliegue a la vez por host.
exec 9>"$RAIZ/.deploy.lock"
flock -n 9 || fallar "otro despliegue en curso en este host"

SHA="$(basename "$ARTEFACTO" | sed -E 's/^corelana-([0-9a-f]+)\.tar\.gz$/\1/')"
NUEVO="$RAIZ/releases/$(date -u +%Y%m%d%H%M%S)-${SHA}"
ANTERIOR="$(readlink -f "$RAIZ/current" || true)"

log "release nuevo: $NUEVO (anterior: ${ANTERIOR:-ninguno})"

# 1. Extraer
mkdir -p "$NUEVO"
tar -xzf "$ARTEFACTO" -C "$NUEVO"
rm -rf "$NUEVO/storage"
ln -sfn "$RAIZ/shared/storage" "$NUEVO/storage"
ln -sfn "$RAIZ/shared/.env" "$NUEVO/.env"
chown -R "$USUARIO_APP:$USUARIO_APP" "$NUEVO"
mkdir -p "$NUEVO/bootstrap/cache" && chown "$USUARIO_APP:$USUARIO_APP" "$NUEVO/bootstrap/cache"

# 2. Migraciones (solo host designado)
if [[ $MIGRAR -eq 1 ]]; then
    [[ -f "$MARCA_MIGRADOR" ]] || fallar "--migrar pedido pero este host no es el designado ($MARCA_MIGRADOR)"
    [[ -f "$ENTORNO_MIGRACIONES" ]] || fallar "falta $ENTORNO_MIGRACIONES"
    # sudo limpia el entorno: las variables se cargan DENTRO del shell del usuario de la app.
    # Las variables del entorno de proceso tienen prioridad sobre .env (Dotenv inmutable).
    artisan_migraciones() {
        sudo -u "$USUARIO_APP" -H bash -c 'set -a; . "$0"; set +a; exec "$@"' \
            "$ENTORNO_MIGRACIONES" "$PHP" "$NUEVO/artisan" "$@" --no-interaction
    }
    log "migraciones pendientes:"
    artisan_migraciones migrate:status --pending || true
    log "ejecutando migrate --force --isolated"
    if ! artisan_migraciones migrate --force --isolated; then
        rm -rf "$NUEVO"
        fallar "migración fallida: el symlink NO se cambió. Revisar estado de la BD manualmente (nunca rollback automático)."
    fi
fi

# 3. Calentar cachés en el release nuevo (antes de exponerlo)
artisan "$NUEVO" config:cache
artisan "$NUEVO" route:cache
artisan "$NUEVO" view:cache
artisan "$NUEVO" event:cache
artisan "$NUEVO" about --only=environment >/dev/null

# 4. Cambio atómico del symlink
cambiar_symlink() {
    ln -sfn "$1" "$RAIZ/current.tmp"
    mv -Tf "$RAIZ/current.tmp" "$RAIZ/current"
}

recargar_procesos() {
    local release="$1"
    if [[ "$ROL" == "web" || "$ROL" == "todo" ]]; then
        # reload (no restart): workers terminan sus solicitudes; OPcache se vacía.
        systemctl reload "$FPM_SERVICIO"
    fi
    if [[ "$ROL" == "workers" || "$ROL" == "todo" ]]; then
        # Horizon termina jobs en curso y systemd/supervisor lo relanza en el release nuevo.
        if systemctl is-enabled --quiet corelana-horizon 2>/dev/null; then
            artisan "$release" horizon:terminate || true
        fi
        artisan "$release" queue:restart || true
        systemctl restart corelana-outbox 2>/dev/null || true
        systemctl restart corelana-scheduler 2>/dev/null || true
        if systemctl is-enabled --quiet corelana-reverb 2>/dev/null; then
            artisan "$release" reverb:restart || true
        fi
    fi
}

cambiar_symlink "$NUEVO"
recargar_procesos "$NUEVO"
log "symlink cambiado a $NUEVO"

# 5. Verificación de salud
verificar() {
    local ruta intentos=0
    for ruta in /up "$RUTA_LISTO"; do
        intentos=0
        until curl -fsS -o /dev/null -m 5 -H "Host: $HOST_CABECERA" "$URL_SALUD$ruta"; do
            intentos=$((intentos + 1))
            [[ $intentos -ge 10 ]] && { log "salud FALLÓ en $ruta"; return 1; }
            sleep 3
        done
    done
    return 0
}

if [[ "$ROL" == "web" || "$ROL" == "todo" ]]; then
    if ! verificar; then
        if [[ -n "$ANTERIOR" && -d "$ANTERIOR" ]]; then
            log "ROLLBACK del symlink a $ANTERIOR (la BD NO se revierte)"
            cambiar_symlink "$ANTERIOR"
            recargar_procesos "$ANTERIOR"
            verificar || log "ATENCIÓN: el release anterior tampoco pasa salud; escalar (runbook caida-servidor-app)"
        fi
        fallar "despliegue revertido en este host"
    fi
fi

if [[ "$ROL" == "workers" ]]; then
    sleep 10
    if systemctl is-enabled --quiet corelana-horizon 2>/dev/null; then
        artisan "$NUEVO" horizon:status || fallar "Horizon no está corriendo tras el despliegue"
    fi
fi

# 6. Limpieza de releases viejos (conserva N, nunca el actual ni el anterior)
cd "$RAIZ/releases"
ls -1dt -- */ | tail -n +"$((CONSERVAR_RELEASES + 1))" | while read -r viejo; do
    [[ "$RAIZ/releases/${viejo%/}" == "$NUEVO" || "$RAIZ/releases/${viejo%/}" == "$ANTERIOR" ]] && continue
    rm -rf -- "$RAIZ/releases/${viejo%/}"
done

log "despliegue OK: $NUEVO"
