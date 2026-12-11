#!/usr/bin/env bash
# =============================================================================
# CoreLana — construye el artefacto inmutable de release (en CI, Linux, PHP 8.4 + Node 22).
#   construir-artefacto.sh  ->  dist/corelana-<sha>.tar.gz
# Mismo artefacto para todos los hosts y entornos; la configuración vive en shared/.env.
# =============================================================================
set -Eeuo pipefail
cd "$(git rev-parse --show-toplevel)"

SHA="$(git rev-parse --short=12 HEAD)"
TRABAJO="$(mktemp -d)"
trap 'rm -rf "$TRABAJO"' EXIT

git archive --format=tar HEAD | tar -x -C "$TRABAJO"
cd "$TRABAJO"

export COMPOSER_NO_INTERACTION=1 PUPPETEER_SKIP_DOWNLOAD=true
composer install --no-dev --prefer-dist --optimize-autoloader --no-progress
npm ci --no-audit --no-fund
npm run build
# Browsershot necesita puppeteer en node_modules en tiempo de ejecución: dejar solo deps de producción.
npm prune --omit=dev
rm -rf tests k6 docs infra .github storage/logs/* bootstrap/cache/*.php
echo "$SHA" > REVISION

mkdir -p "$OLDPWD/dist"
tar -czf "$OLDPWD/dist/corelana-${SHA}.tar.gz" .
sha256sum "$OLDPWD/dist/corelana-${SHA}.tar.gz" > "$OLDPWD/dist/corelana-${SHA}.tar.gz.sha256"
echo "dist/corelana-${SHA}.tar.gz"
