#!/usr/bin/env bash
# =============================================================================
# CoreLana — comandos comunes del compose de staging (docker/docker-compose.yml).
# Solo local/staging: NO despliega a ningún servidor (ver docs/operacion/despliegue.md).
#
#   scripts/docker.sh construir            construye la imagen corelana/app:staging
#   scripts/docker.sh arrancar             datos -> migraciones (paso único) -> web, colas, scheduler, outbox
#   scripts/docker.sh migrar               solo migraciones (migrate --force --isolated)
#   scripts/docker.sh detener              detiene todo (respeta stop_grace_period)
#   scripts/docker.sh estado               servicios y healthchecks
#   scripts/docker.sh logs [servicio]      logs JSON en vivo
#   scripts/docker.sh artisan <args...>    php artisan en un contenedor efímero
#   scripts/docker.sh psql                 consola psql al primario como corelana
#   scripts/docker.sh salud                GET /up, /listo y /api/v1/salud
#   scripts/docker.sh pruebas [ruta]       Pest local contra la base corelana_t3 (no usa Docker)
#   scripts/docker.sh openapi              regenera docs/api/openapi.json
#   scripts/docker.sh limpiar              BORRA contenedores y VOLÚMENES de staging (pide confirmación)
# =============================================================================
set -euo pipefail
RAIZ="$(cd "$(dirname "$0")/.." && pwd)"
COMPOSE=(docker compose -f "$RAIZ/docker/docker-compose.yml")
PUERTO="${CORELANA_HTTP_PORT:-8088}"

cmd="${1:-ayuda}"; shift || true

case "$cmd" in
  construir)
    "${COMPOSE[@]}" build \
      --build-arg VERSION="$(git -C "$RAIZ" describe --tags --always 2>/dev/null || echo dev)" \
      --build-arg COMMIT="$(git -C "$RAIZ" rev-parse --short HEAD 2>/dev/null || echo unknown)" web
    ;;
  arrancar)
    "${COMPOSE[@]}" up -d --wait postgres redis minio mailpit
    "${COMPOSE[@]}" run --rm minio-init
    "${COMPOSE[@]}" run --rm migrar
    "${COMPOSE[@]}" up -d --wait web colas scheduler outbox
    echo "CoreLana en http://localhost:${PUERTO}  ·  correo: http://localhost:${CORELANA_MAILPIT_PORT:-8026}"
    ;;
  migrar)
    "${COMPOSE[@]}" run --rm migrar
    ;;
  detener)
    "${COMPOSE[@]}" stop
    ;;
  estado)
    "${COMPOSE[@]}" ps
    ;;
  logs)
    "${COMPOSE[@]}" logs -f --tail=200 "$@"
    ;;
  artisan)
    "${COMPOSE[@]}" run --rm -e CORELANA_ROL=comando web php artisan "$@"
    ;;
  psql)
    "${COMPOSE[@]}" exec postgres psql -U corelana -d corelana
    ;;
  salud)
    for ruta in /up /listo /api/v1/salud; do
      printf '%-16s ' "$ruta"; curl -s -o /dev/null -w '%{http_code}\n' "http://localhost:${PUERTO}${ruta}" || true
    done
    ;;
  pruebas)
    cd "$RAIZ"
    DB_DATABASE="${DB_DATABASE:-corelana_t3}" php artisan test "$@"
    ;;
  openapi)
    cd "$RAIZ" && php artisan corelana:api:openapi
    ;;
  limpiar)
    read -r -p "Esto borra los volúmenes de STAGING (pgdata, redis, minio). Escriba 'borrar': " r
    [[ "$r" == "borrar" ]] && "${COMPOSE[@]}" down -v --remove-orphans
    ;;
  ayuda|*)
    sed -n '2,20p' "$0"
    ;;
esac
