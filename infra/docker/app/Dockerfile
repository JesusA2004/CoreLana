# syntax=docker/dockerfile:1.7
# =============================================================================
# CoreLana — imagen de aplicación (multi-stage)
#
#   Objetivos (docker build --target <objetivo>):
#     base     PHP 8.4 FPM + extensiones (pdo_pgsql, intl, bcmath, gmp, gd, redis, pcntl, zip, opcache)
#     dev      base + composer + node + chromium (para docker-compose.yml de desarrollo, código montado)
#     vendor   dependencias composer de producción
#     assets   build de Vite (requiere PHP: el plugin wayfinder ejecuta artisan)
#     app      imagen de producción: php-fpm, usuario no root, opcache sin revalidación,
#              node + puppeteer + chromium para Browsershot. También ejecuta horizon,
#              scheduler, reverb y el relevo del outbox (mismo artefacto, distinto comando).
#     web      nginx con los archivos estáticos de public/ (para despliegues en contenedores)
#
#   Construcción (desde la raíz del repo):
#     docker build -f infra/docker/app/Dockerfile --target app -t corelana/app:$(git rev-parse --short HEAD) .
#     docker build -f infra/docker/app/Dockerfile --target web -t corelana/web:$(git rev-parse --short HEAD) .
#
#   Fijar imágenes por digest (@sha256:...) en CI antes de producción.
# =============================================================================

ARG PHP_VERSION=8.4
ARG NODE_VERSION=22
ARG DEBIAN_RELEASE=bookworm

# -----------------------------------------------------------------------------
FROM node:${NODE_VERSION}-${DEBIAN_RELEASE}-slim AS node

# -----------------------------------------------------------------------------
FROM composer:2 AS composer

# -----------------------------------------------------------------------------
FROM php:${PHP_VERSION}-fpm-${DEBIAN_RELEASE} AS base

# Instalador de extensiones mantenido por la comunidad (resuelve dependencias de sistema).
ADD --chmod=0755 https://github.com/mlocati/docker-php-extension-installer/releases/latest/download/install-php-extensions /usr/local/bin/

RUN set -eux; \
    install-php-extensions \
        pdo_pgsql pgsql intl bcmath gmp gd zip opcache pcntl sockets redis exif; \
    apt-get update; \
    apt-get install -y --no-install-recommends \
        libfcgi-bin \
        tini \
        ca-certificates \
        postgresql-client \
        unzip; \
    rm -rf /var/lib/apt/lists/*

# Usuario no root fijo (uid/gid 10001) para volúmenes predecibles.
RUN groupadd --system --gid 10001 corelana \
 && useradd --system --uid 10001 --gid corelana --home-dir /var/www --shell /usr/sbin/nologin corelana

COPY infra/docker/app/php/php.ini         /usr/local/etc/php/conf.d/90-corelana.ini
COPY infra/docker/app/php/opcache.ini     /usr/local/etc/php/conf.d/91-opcache.ini
COPY infra/php-fpm/www.conf               /usr/local/etc/php-fpm.d/www.conf
# Quitar el pool por defecto de la imagen oficial (zz-docker.conf define listen=9000; lo dejamos).
RUN rm -f /usr/local/etc/php-fpm.d/www.conf.default

WORKDIR /var/www/html

# -----------------------------------------------------------------------------
# Chromium para Browsershot (PDF). Se usa el de Debian, no la descarga de puppeteer.
FROM base AS chromium
RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends \
        chromium \
        fonts-dejavu-core fonts-liberation fonts-noto-color-emoji fonts-noto-core; \
    rm -rf /var/lib/apt/lists/*
ENV BROWSERSHOT_CHROME_PATH=/usr/bin/chromium \
    BROWSERSHOT_NODE_BINARY=/usr/local/bin/node \
    PUPPETEER_SKIP_DOWNLOAD=true
COPY --from=node /usr/local/bin/node /usr/local/bin/node

# -----------------------------------------------------------------------------
FROM chromium AS dev
COPY --from=composer /usr/bin/composer /usr/bin/composer
COPY --from=node /usr/local/lib/node_modules /usr/local/lib/node_modules
RUN ln -s /usr/local/lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm \
 && ln -s /usr/local/lib/node_modules/npm/bin/npx-cli.js /usr/local/bin/npx
# En desarrollo opcache revalida archivos.
RUN printf "opcache.validate_timestamps=1\nopcache.revalidate_freq=0\n" > /usr/local/etc/php/conf.d/99-dev.ini
USER corelana
CMD ["php-fpm", "-F"]

# -----------------------------------------------------------------------------
FROM base AS vendor
COPY --from=composer /usr/bin/composer /usr/bin/composer
ENV COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_NO_INTERACTION=1
COPY composer.json composer.lock ./
RUN --mount=type=cache,target=/root/.composer/cache \
    composer install --no-dev --no-scripts --no-autoloader --prefer-dist
COPY . .
RUN composer dump-autoload --no-dev --optimize \
 && php artisan package:discover --ansi

# -----------------------------------------------------------------------------
FROM vendor AS assets
COPY --from=node /usr/local/bin/node /usr/local/bin/node
COPY --from=node /usr/local/lib/node_modules /usr/local/lib/node_modules
RUN ln -s /usr/local/lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm
ENV PUPPETEER_SKIP_DOWNLOAD=true APP_ENV=production DB_CONNECTION=pgsql
RUN --mount=type=cache,target=/root/.npm \
    npm ci --no-audit --no-fund \
 && npm run build \
 && rm -rf node_modules

# Solo puppeteer (lo requiere vendor/spatie/browsershot/bin/browser.cjs en tiempo de ejecución).
FROM node AS puppeteer
WORKDIR /opt/browsershot
COPY package.json /tmp/package.json
ENV PUPPETEER_SKIP_DOWNLOAD=true
RUN set -eux; \
    VERSION="$(node -p "require('/tmp/package.json').dependencies.puppeteer")"; \
    npm init -y >/dev/null; \
    npm install --omit=dev --no-audit --no-fund "puppeteer@${VERSION}"

# -----------------------------------------------------------------------------
FROM chromium AS app
ENV APP_ENV=production \
    LOG_CHANNEL=stderr \
    LOG_STDERR_FORMATTER=Monolog\\Formatter\\JsonFormatter

COPY --from=vendor  --chown=corelana:corelana /var/www/html /var/www/html
COPY --from=assets  --chown=corelana:corelana /var/www/html/public/build /var/www/html/public/build
COPY --from=puppeteer --chown=corelana:corelana /opt/browsershot/node_modules /var/www/html/node_modules
COPY --chmod=0755 infra/docker/app/entrypoint.sh /usr/local/bin/corelana-entrypoint

RUN rm -rf tests .github k6 infra docs \
 && mkdir -p storage/framework/cache storage/framework/sessions storage/framework/views storage/logs bootstrap/cache \
 && chown -R corelana:corelana storage bootstrap/cache

USER corelana

# Salud de php-fpm (ping.path=/fpm-ping en infra/php-fpm/www.conf).
# Para contenedores horizon/scheduler/reverb, docker-compose sobrescribe el healthcheck.
HEALTHCHECK --interval=15s --timeout=3s --start-period=20s --retries=3 \
  CMD SCRIPT_NAME=/fpm-ping SCRIPT_FILENAME=/fpm-ping REQUEST_METHOD=GET \
      cgi-fcgi -bind -connect 127.0.0.1:9000 | grep -q pong || exit 1

EXPOSE 9000
ENTRYPOINT ["/usr/bin/tini", "--", "corelana-entrypoint"]
CMD ["php-fpm", "-F"]

# -----------------------------------------------------------------------------
FROM nginx:1.27-alpine AS web
COPY infra/nginx/snippets/ /etc/nginx/snippets/
COPY infra/nginx/contenedor.conf /etc/nginx/conf.d/default.conf
COPY --from=assets /var/www/html/public /var/www/html/public
HEALTHCHECK --interval=15s --timeout=3s CMD wget -qO- http://127.0.0.1/nginx-salud || exit 1
