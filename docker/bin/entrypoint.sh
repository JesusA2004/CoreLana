#!/usr/bin/env sh
# =============================================================================
# CoreLana — entrypoint de docker/Dockerfile. Elige el rol con CORELANA_ROL.
# NUNCA ejecuta migraciones salvo en el rol "migrar" (paso único y explícito del despliegue).
# =============================================================================
set -eu

cd /var/www/html
ROL="${CORELANA_ROL:-web}"

# ---- valores por defecto de concurrencia (sobrescribibles por entorno) --------------------
export PHP_FPM_MAX_CHILDREN="${PHP_FPM_MAX_CHILDREN:-16}"
export QUEUE_CONNECTION="${QUEUE_CONNECTION:-redis}"
if [ -z "${QUEUE_CONNECTION_LARGOS:-}" ]; then
    if [ "$QUEUE_CONNECTION" = "redis" ]; then QUEUE_CONNECTION_LARGOS=redis-largos; else QUEUE_CONNECTION_LARGOS="$QUEUE_CONNECTION"; fi
fi
export QUEUE_CONNECTION_LARGOS
export COLA_PAGOS_PROCESOS="${COLA_PAGOS_PROCESOS:-2}"
export COLA_EVENTOS_PROCESOS="${COLA_EVENTOS_PROCESOS:-2}"
export COLA_OPERACION_PROCESOS="${COLA_OPERACION_PROCESOS:-2}"
export COLA_DOCUMENTOS_PROCESOS="${COLA_DOCUMENTOS_PROCESOS:-2}"
export COLA_REPORTES_PROCESOS="${COLA_REPORTES_PROCESOS:-2}"
export CORELANA_INSTANCIA="${CORELANA_INSTANCIA:-${ROL}-$(hostname)}"

# ---- comprobaciones de arranque (fallar rápido con mensaje claro) -------------------------
if [ "$ROL" != "comando" ]; then
    if [ -z "${APP_KEY:-}" ]; then
        echo '{"nivel":"critico","canal":"entrypoint","mensaje":"APP_KEY no definida"}' >&2
        exit 64
    fi
    if [ "${APP_ENV:-production}" = "production" ] && [ "${APP_DEBUG:-false}" = "true" ]; then
        echo '{"nivel":"critico","canal":"entrypoint","mensaje":"APP_DEBUG=true en producción"}' >&2
        exit 64
    fi
fi

# ---- cachés del framework con las variables reales del entorno ---------------------------
if [ "${APP_ENV:-production}" = "production" ] && [ "${CORELANA_OMITIR_CACHE:-0}" != "1" ] && [ "$ROL" != "comando" ]; then
    php artisan config:cache --no-ansi -q
    php artisan route:cache --no-ansi -q
    php artisan view:cache --no-ansi -q
    php artisan event:cache --no-ansi -q
fi

mkdir -p /run/supervisor /run/nginx
CONF=/etc/supervisor/corelana

usar_rol() {
    cp "$CONF/$1.conf" /run/supervisor/rol.conf
    exec supervisord -c "$CONF/supervisord.conf"
}

case "$ROL" in
    web)
        usar_rol web
        ;;
    colas)
        if [ -d vendor/laravel/horizon ] && [ "${CORELANA_SIN_HORIZON:-0}" != "1" ] && [ "$QUEUE_CONNECTION" = "redis" ]; then
            usar_rol horizon
        fi
        usar_rol colas
        ;;
    scheduler|outbox)
        usar_rol "$ROL"
        ;;
    reverb)
        if [ ! -d vendor/laravel/reverb ]; then
            echo '{"nivel":"error","canal":"entrypoint","mensaje":"laravel/reverb no está instalado; rol reverb no disponible"}' >&2
            exit 78
        fi
        usar_rol reverb
        ;;
    migrar)
        # Directo al primario (no por PgBouncer en modo transacción): DDL y advisory lock de --isolated.
        exec php artisan migrate --force --isolated --no-interaction
        ;;
    comando)
        exec "$@"
        ;;
    *)
        echo "{\"nivel\":\"critico\",\"canal\":\"entrypoint\",\"mensaje\":\"CORELANA_ROL desconocido: $ROL\"}" >&2
        exit 64
        ;;
esac
