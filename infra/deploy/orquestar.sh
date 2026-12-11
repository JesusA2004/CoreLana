#!/usr/bin/env bash
# =============================================================================
# CoreLana — orquestación de despliegue en varios hosts (ejecutar desde el bastión/CI).
#
#   orquestar.sh <artefacto.tar.gz> <archivo_hosts>
#
# archivo_hosts (ver hosts.example):  <host> <rol> [migrador]
# Orden:
#   1) host migrador: migraciones (expand) + su propio release
#   2) workers (uno a la vez)       — horizon:terminate drena jobs
#   3) web (uno a la vez, con drain en HAProxy) — siempre queda capacidad atendiendo
# Si un host falla, se detiene la ola: los hosts ya actualizados quedan en el release nuevo
# (compatible por expand/contract) y los restantes en el anterior. Decidir manualmente.
# =============================================================================
set -Eeuo pipefail

ARTEFACTO="${1:?artefacto}"
HOSTS="${2:?archivo de hosts}"
HAPROXY_HOSTS="${CORELANA_HAPROXY_HOSTS:-}"          # p. ej. "lb1 lb2"
HAPROXY_SOCKET="${CORELANA_HAPROXY_SOCKET:-/run/haproxy/admin.sock}"
SSH="ssh -o BatchMode=yes"
REMOTO_TMP="/tmp/$(basename "$ARTEFACTO")"

log() { printf '[%s] [orquestar] %s\n' "$(date -u +%FT%TZ)" "$*"; }

haproxy_estado() {   # $1 servidor (web/web1) $2 ready|drain|maint
    for lb in $HAPROXY_HOSTS; do
        $SSH "$lb" "echo 'set server $1 state $2' | sudo socat stdio $HAPROXY_SOCKET" || true
    done
}

desplegar() {   # host rol [--migrar]
    local host="$1" rol="$2"; shift 2
    log "→ $host ($rol) $*"
    scp -q "$ARTEFACTO" "$host:$REMOTO_TMP"
    $SSH "$host" "sudo /srv/corelana/bin/deploy.sh --artefacto $REMOTO_TMP --rol $rol $*"
}

mapfile -t LINEAS < <(grep -vE '^\s*(#|$)' "$HOSTS")

# Validar: exactamente un migrador
MIGRADORES=$(printf '%s\n' "${LINEAS[@]}" | awk '$3=="migrador"' | wc -l)
[[ "$MIGRADORES" -eq 1 ]] || { log "debe haber exactamente 1 host migrador (hay $MIGRADORES)"; exit 1; }

# 1) migrador
for l in "${LINEAS[@]}"; do
    read -r host rol extra <<<"$l"
    if [[ "${extra:-}" == "migrador" ]]; then
        [[ "$rol" == "web" ]] && haproxy_estado "web/$host" drain && sleep 15
        desplegar "$host" "$rol" --migrar
        [[ "$rol" == "web" ]] && haproxy_estado "web/$host" ready
    fi
done

# 2) workers, 3) web
for fase in workers todo web; do
    for l in "${LINEAS[@]}"; do
        read -r host rol extra <<<"$l"
        [[ "$rol" == "$fase" && "${extra:-}" != "migrador" ]] || continue
        if [[ "$rol" == "web" || "$rol" == "todo" ]]; then
            haproxy_estado "web/$host" drain
            sleep 15    # > duración típica de solicitud; las largas terminan en php-fpm reload
        fi
        desplegar "$host" "$rol"
        [[ "$rol" == "web" || "$rol" == "todo" ]] && haproxy_estado "web/$host" ready
    done
done

log "despliegue completo"
