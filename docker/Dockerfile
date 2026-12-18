# syntax=docker/dockerfile:1.7
# =============================================================================
# CoreLana — imagen de PRODUCCIÓN / staging "una imagen, varios roles".
#
#   Misma imagen inmutable para todos los procesos; el rol se elige con CORELANA_ROL:
#     web        nginx + php-fpm (supervisord)                       puerto 8080
#     colas      Horizon si está instalado (laravel/horizon); si no, queue:work por cola
#                con concurrencia limitada (reportes y documentos acotados)
#     scheduler  php artisan schedule:work (onOneServer coordina varios nodos)
#     reverb     php artisan reverb:start (requiere laravel/reverb)    puerto 8081
#     outbox     relevo continuo del outbox (FOR UPDATE SKIP LOCKED)
#     migrar     php artisan migrate --force --isolated y termina (paso ÚNICO del despliegue)
#     comando    ejecuta el CMD tal cual (p. ej. `php artisan tinker` en un contenedor efímero)
#
#   Construir (desde la raíz del repo):
#     docker build -f docker/Dockerfile -t corelana/app:$(git rev-parse --short HEAD) .
#
#   Relación con infra/docker/app/Dockerfile: aquel separa php-fpm y nginx en contenedores
#   (imagen "app" + "web") para la topología distribuida de docs/arquitectura-distribuida.md.
#   Esta imagen empaqueta nginx+php-fpm en el rol web para staging y despliegues pequeños
#   (un contenedor por rol), y usa chrome-headless-shell en lugar del chromium de Debian.
#
#   Fijar las imágenes base por digest (@sha256:...) antes de producción (ver docs/operacion/despliegue.md).
# =============================================================================

ARG PHP_VERSION=8.4
ARG NODE_VERSION=22
ARG DEBIAN_RELEASE=bookworm
# Versión de chrome-headless-shell compatible con la versión de puppeteer de package.json.
# "stable" sirve para staging; en producción fijar el número (p. ej. 139.0.7258.66).
ARG CHROME_HEADLESS_VERSION=stable

# -----------------------------------------------------------------------------
FROM node:${NODE_VERSION}-${DEBIAN_RELEASE}-slim AS node
FROM composer:2 AS composer

# -----------------------------------------------------------------------------
# Base PHP con las extensiones requeridas por CoreLana.
FROM php:${PHP_VERSION}-fpm-${DEBIAN_RELEASE} AS php-base

ADD --chmod=0755 https://github.com/mlocati/docker-php-extension-installer/releases/latest/download/install-php-extensions /usr/local/bin/

RUN set -eux; \
    install-php-extensions \
        pdo_pgsql pgsql intl gd bcmath gmp opcache pcntl posix zip sockets redis exif; \
    apt-get update; \
    apt-get install -y --no-install-recommends \
        ca-certificates curl tini unzip libfcgi-bin postgresql-client; \
    rm -rf /var/lib/apt/lists/*

RUN groupadd --system --gid 10001 corelana \
 && useradd --system --uid 10001 --gid corelana --home-dir /var/www --shell /usr/sbin/nologin corelana

WORKDIR /var/www/html

# -----------------------------------------------------------------------------
# Dependencias Composer de producción (capa cacheable por composer.lock).
FROM php-base AS vendor
COPY --from=composer /usr/bin/composer /usr/bin/composer
ENV COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_NO_INTERACTION=1
COPY composer.json composer.lock ./
RUN --mount=type=cache,target=/root/.composer/cache \
    composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-progress
COPY . .
RUN composer dump-autoload --no-dev --optimize --classmap-authoritative \
 && php artisan package:discover --ansi

# -----------------------------------------------------------------------------
# Build de Vite. Requiere PHP (el plugin wayfinder ejecuta artisan para generar rutas tipadas).
FROM vendor AS assets
COPY --from=node /usr/local/bin/node /usr/local/bin/node
COPY --from=node /usr/local/lib/node_modules /usr/local/lib/node_modules
RUN ln -s /usr/local/lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm \
 && ln -s /usr/local/lib/node_modules/npm/bin/npx-cli.js /usr/local/bin/npx
ENV PUPPETEER_SKIP_DOWNLOAD=true APP_ENV=production DB_CONNECTION=pgsql
RUN --mount=type=cache,target=/root/.npm \
    npm ci --no-audit --no-fund \
 && npm run build \
 && rm -rf node_modules

# -----------------------------------------------------------------------------
# Puppeteer (lo usa vendor/spatie/browsershot/bin/browser.cjs) + chrome-headless-shell.
FROM node AS chrome
ARG CHROME_HEADLESS_VERSION
WORKDIR /opt/browsershot
COPY package.json /tmp/package.json
ENV PUPPETEER_SKIP_DOWNLOAD=true
RUN set -eux; \
    VERSION="$(node -p "require('/tmp/package.json').dependencies.puppeteer")"; \
    npm init -y >/dev/null; \
    npm install --omit=dev --no-audit --no-fund "puppeteer@${VERSION}"; \
    npx --yes @puppeteer/browsers install "chrome-headless-shell@${CHROME_HEADLESS_VERSION}" --path /opt/chrome; \
    BIN="$(find /opt/chrome -type f -name chrome-headless-shell | head -n1)"; \
    test -x "$BIN"; \
    ln -s "$BIN" /opt/chrome/chrome-headless-shell

# -----------------------------------------------------------------------------
# Imagen final.
FROM php-base AS runtime

# nginx + supervisord + librerías de sistema que necesita chrome-headless-shell + fuentes para PDF.
RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends \
        nginx supervisor \
        libnss3 libatk1.0-0 libatk-bridge2.0-0 libcups2 libdrm2 libxkbcommon0 libxcomposite1 \
        libxdamage1 libxfixes3 libxrandr2 libgbm1 libasound2 libpango-1.0-0 libcairo2 libxshmfence1 \
        fonts-dejavu-core fonts-liberation fonts-noto-core fonts-noto-color-emoji; \
    rm -rf /var/lib/apt/lists/* /etc/nginx/sites-enabled/default; \
    mkdir -p /var/lib/nginx /var/log/nginx /run/nginx /run/php /var/log/supervisor; \
    chown -R corelana:corelana /var/lib/nginx /var/log/nginx /run/nginx /run/php /var/log/supervisor

COPY --from=node /usr/local/bin/node /usr/local/bin/node
COPY --from=chrome /opt/chrome /opt/chrome
COPY --from=chrome --chown=corelana:corelana /opt/browsershot/node_modules /var/www/html/node_modules

COPY docker/php/php.ini        /usr/local/etc/php/conf.d/90-corelana.ini
COPY docker/php/opcache.ini    /usr/local/etc/php/conf.d/91-opcache.ini
COPY docker/php/www.conf       /usr/local/etc/php-fpm.d/www.conf
RUN rm -f /usr/local/etc/php-fpm.d/zz-docker.conf /usr/local/etc/php-fpm.d/www.conf.default
COPY docker/nginx/nginx.conf   /etc/nginx/nginx.conf
COPY docker/nginx/corelana.conf /etc/nginx/conf.d/corelana.conf
COPY docker/supervisor/        /etc/supervisor/corelana/
COPY --chmod=0755 docker/bin/entrypoint.sh  /usr/local/bin/corelana-entrypoint
COPY --chmod=0755 docker/bin/healthcheck.sh /usr/local/bin/corelana-healthcheck

COPY --from=vendor --chown=corelana:corelana /var/www/html /var/www/html
COPY --from=assets --chown=corelana:corelana /var/www/html/public/build /var/www/html/public/build

RUN rm -rf tests k6 infra docs docker .github scripts node_modules/.cache \
 && mkdir -p storage/framework/cache storage/framework/sessions storage/framework/views storage/logs bootstrap/cache \
 && chown -R corelana:corelana storage bootstrap/cache

ENV APP_ENV=production \
    APP_DEBUG=false \
    LOG_CHANNEL=stderr \
    LOG_STDERR_FORMATTER=Monolog\\Formatter\\JsonFormatter \
    BROWSERSHOT_CHROME_PATH=/opt/chrome/chrome-headless-shell \
    BROWSERSHOT_NODE_BINARY=/usr/local/bin/node \
    PUPPETEER_SKIP_DOWNLOAD=true \
    CORELANA_ROL=web

ARG VERSION=dev
ARG COMMIT=unknown
LABEL org.opencontainers.image.title="corelana" \
      org.opencontainers.image.version="${VERSION}" \
      org.opencontainers.image.revision="${COMMIT}"
ENV CORELANA_VERSION=${VERSION} CORELANA_COMMIT=${COMMIT}

USER corelana
EXPOSE 8080 8081

HEALTHCHECK --interval=15s --timeout=5s --start-period=30s --retries=3 CMD ["corelana-healthcheck"]

ENTRYPOINT ["/usr/bin/tini", "--", "corelana-entrypoint"]
CMD []
