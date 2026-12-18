#!/usr/bin/env bash
# =============================================================================
# Fragmentos (shards) de Pest para CI, por directorio de pruebas.
#
#   scripts/ci/shards.sh rutas <shard>   imprime las rutas del shard (para vendor/bin/pest)
#   scripts/ci/shards.sh lista           imprime los nombres de shard
#   scripts/ci/shards.sh verificar       falla si algún tests/Feature/<Dir> o archivo suelto
#                                        no pertenece a ningún shard (evita pruebas huérfanas)
#
# Balance aproximado por número de pruebas (dic-2026). Al crear un dominio nuevo, agregarlo aquí.
# =============================================================================
set -euo pipefail
cd "$(dirname "$0")/../.."

declare -A SHARDS=(
  [unit]="tests/Unit"
  [creditos]="tests/Feature/Creditos tests/Feature/Pagos tests/Feature/Desembolsos tests/Feature/Reestructuras tests/Feature/Fondeo"
  [caja]="tests/Feature/Caja tests/Feature/Tesoreria tests/Feature/Contabilidad"
  [originacion]="tests/Feature/Originacion tests/Feature/Personas tests/Feature/Productos tests/Feature/Riesgos tests/Feature/Grupos tests/Feature/Gastos"
  [campo]="tests/Feature/Rutas tests/Feature/Cobranza tests/Feature/Sincronizacion tests/Feature/Impresion tests/Feature/Comunicaciones tests/Feature/Reportes"
  [plataforma]="tests/Feature/Seguridad tests/Feature/Organizacion tests/Feature/Auditoria tests/Feature/Nucleo tests/Feature/Integral tests/Feature/Auth tests/Feature/Settings tests/Feature/DashboardTest.php tests/Feature/ExampleTest.php"
)
ORDEN=(unit creditos caja originacion campo plataforma)

case "${1:-}" in
  rutas)
    shard="${2:?shard requerido}"
    [[ -n "${SHARDS[$shard]:-}" ]] || { echo "shard desconocido: $shard" >&2; exit 2; }
    # Solo rutas existentes (un dominio puede no tener pruebas aún).
    for r in ${SHARDS[$shard]}; do [[ -e "$r" ]] && printf '%s ' "$r"; done
    echo
    ;;
  lista)
    printf '%s\n' "${ORDEN[@]}"
    ;;
  verificar)
    asignadas=" "
    for s in "${ORDEN[@]}"; do asignadas+="${SHARDS[$s]} "; done
    faltan=0
    for r in tests/Feature/*; do
      [[ -d "$r" || "$r" == *Test.php ]] || continue
      if [[ "$asignadas" != *" $r "* ]]; then
        echo "::error::$r no está asignado a ningún shard (scripts/ci/shards.sh)"
        faltan=1
      fi
    done
    exit "$faltan"
    ;;
  *)
    echo "uso: $0 {rutas <shard>|lista|verificar}" >&2
    exit 2
    ;;
esac
