#!/usr/bin/env sh
# Healthcheck por rol (HEALTHCHECK de docker/Dockerfile y de docker/docker-compose.yml).
#  web        nginx responde y php-fpm contesta pong; /up confirma que Laravel arranca.
#  colas/...  supervisord vivo y todos sus programas en RUNNING.
#  migrar     sin healthcheck (contenedor efímero).
set -eu
ROL="${CORELANA_ROL:-web}"

programas_en_ejecucion() {
    # Falla si algún programa no está RUNNING (FATAL, BACKOFF, EXITED).
    salida="$(supervisorctl -c /etc/supervisor/corelana/supervisord.conf status 2>/dev/null || true)"
    [ -n "$salida" ] || exit 1
    echo "$salida" | grep -vq 'RUNNING' && exit 1
    exit 0
}

case "$ROL" in
    web)
        SCRIPT_NAME=/fpm-ping SCRIPT_FILENAME=/fpm-ping REQUEST_METHOD=GET \
            cgi-fcgi -bind -connect 127.0.0.1:9000 | grep -q pong
        curl -fsS -o /dev/null --max-time 4 http://127.0.0.1:8080/up
        ;;
    colas|horizon|scheduler|outbox|reverb)
        programas_en_ejecucion
        ;;
    *)
        exit 0
        ;;
esac
