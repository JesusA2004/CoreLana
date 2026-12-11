#!/usr/bin/env bash
# CoreLana — publica métricas de respaldos para el colector textfile de node_exporter.
#
# Uso (como usuario postgres, en el host con pgBackRest):
#   backup-metricas.sh                         # tras cada pgbackrest backup (cron/systemd)
#   backup-metricas.sh --prueba-restauracion-ok  # al final de una prueba de restauración exitosa
#
# node_exporter debe arrancar con --collector.textfile.directory=$DIR_TEXTFILE.
# Métricas:
#   corelana_backup_ultimo_exito_timestamp{stanza,tipo="full|diff|incr"}  (epoch, fin del respaldo)
#   corelana_backup_tamano_bytes{stanza,tipo}                             (tamaño en repositorio)
#   corelana_backup_estado_stanza{stanza}                                 (0 = OK según pgbackrest info)
#   corelana_backup_prueba_restauracion_timestamp{stanza}                 (epoch)
#   corelana_backup_metricas_generadas_timestamp                          (epoch)
set -euo pipefail

STANZA="${PGBACKREST_STANZA:-corelana}"
DIR_TEXTFILE="${DIR_TEXTFILE:-/var/lib/node_exporter/textfile}"
ARCHIVO="${DIR_TEXTFILE}/corelana_backup.prom"
ARCHIVO_RESTAURACION="${DIR_TEXTFILE}/corelana_restauracion.prom"

command -v jq >/dev/null || { echo "jq es requerido" >&2; exit 1; }
command -v pgbackrest >/dev/null || { echo "pgbackrest no encontrado" >&2; exit 1; }
mkdir -p "$DIR_TEXTFILE"

ahora="$(date +%s)"

if [[ "${1:-}" == "--prueba-restauracion-ok" ]]; then
    tmp="$(mktemp "${DIR_TEXTFILE}/.restauracion.XXXXXX")"
    {
        echo "# HELP corelana_backup_prueba_restauracion_timestamp Fin de la última prueba de restauración exitosa."
        echo "# TYPE corelana_backup_prueba_restauracion_timestamp gauge"
        echo "corelana_backup_prueba_restauracion_timestamp{stanza=\"${STANZA}\"} ${ahora}"
    } >"$tmp"
    chmod 0644 "$tmp"
    mv -f "$tmp" "$ARCHIVO_RESTAURACION"   # rename atómico: node_exporter nunca lee un archivo a medias
    exit 0
fi

info="$(pgbackrest --stanza="$STANZA" --output=json info)"
estado="$(jq -r '.[0].status.code // 99' <<<"$info")"

tmp="$(mktemp "${DIR_TEXTFILE}/.backup.XXXXXX")"
{
    echo "# HELP corelana_backup_ultimo_exito_timestamp Fin del último respaldo exitoso por tipo."
    echo "# TYPE corelana_backup_ultimo_exito_timestamp gauge"
    for tipo in full diff incr; do
        fin="$(jq -r --arg t "$tipo" '[.[0].backup[]? | select(.type == $t and ((.error // false) == false))] | last | .timestamp.stop // empty' <<<"$info")"
        if [[ -n "$fin" ]]; then echo "corelana_backup_ultimo_exito_timestamp{stanza=\"${STANZA}\",tipo=\"${tipo}\"} ${fin}"; fi
    done

    echo "# HELP corelana_backup_tamano_bytes Tamaño en el repositorio del último respaldo por tipo."
    echo "# TYPE corelana_backup_tamano_bytes gauge"
    for tipo in full diff incr; do
        tam="$(jq -r --arg t "$tipo" '[.[0].backup[]? | select(.type == $t and ((.error // false) == false))] | last | .info.repository.delta // empty' <<<"$info")"
        if [[ -n "$tam" ]]; then echo "corelana_backup_tamano_bytes{stanza=\"${STANZA}\",tipo=\"${tipo}\"} ${tam}"; fi
    done

    echo "# HELP corelana_backup_estado_stanza Código de estado de pgbackrest info (0 = OK)."
    echo "# TYPE corelana_backup_estado_stanza gauge"
    echo "corelana_backup_estado_stanza{stanza=\"${STANZA}\"} ${estado}"

    echo "# HELP corelana_backup_metricas_generadas_timestamp Momento en que se generaron estas métricas."
    echo "# TYPE corelana_backup_metricas_generadas_timestamp gauge"
    echo "corelana_backup_metricas_generadas_timestamp ${ahora}"
} >"$tmp"
chmod 0644 "$tmp"
mv -f "$tmp" "$ARCHIVO"
