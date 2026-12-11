#!/usr/bin/env sh
# Entrypoint de la imagen app. NO ejecuta migraciones: las migraciones son un paso
# único y autorizado del despliegue (infra/deploy/deploy.sh o job "migrar" de compose).
set -eu

cd /var/www/html

# Cachés de framework con la configuración real del entorno (variables inyectadas).
# config:cache se hace en arranque porque las variables cambian por entorno.
if [ "${APP_ENV:-production}" = "production" ] && [ "${CORELANA_OMITIR_CACHE:-0}" != "1" ]; then
    php artisan config:cache --no-ansi -q
    php artisan route:cache --no-ansi -q
    php artisan view:cache --no-ansi -q
    php artisan event:cache --no-ansi -q
fi

exec "$@"
