#!/usr/bin/env bash
# =============================================================================
# CoreLana — prueba de restauración automatizada (host AISLADO de pruebas, nunca producción).
#
#   probar-restauracion.sh [--objetivo "2026-12-01 10:00:00+00"]   (sin objetivo: último punto)
#
# 1. Restaura el último respaldo (+ WAL hasta el objetivo) en un directorio temporal.
# 2. Arranca PostgreSQL en un puerto alterno, SOLO lectura tras la recuperación.
# 3. Ejecuta verificaciones de integridad de negocio.
# 4. Publica la métrica de prueba exitosa (backup-metricas.sh --prueba-restauracion-ok).
# 5. Detiene y borra la instancia temporal.
# Tiempo total = RTO real observado: registrarlo en docs/backup-recovery.md (bitácora de pruebas).
# =============================================================================
set -Eeuo pipefail

STANZA="${PGBACKREST_STANZA:-corelana}"
PGBIN="${PGBIN:-/usr/lib/postgresql/18/bin}"
DIR="${DIR_RESTAURACION:-/var/lib/postgresql/restauracion-prueba}"
PUERTO="${PUERTO_PRUEBA:-55432}"
OBJETIVO=""
[[ "${1:-}" == "--objetivo" ]] && OBJETIVO="$2"

log() { printf '[%s] [restauracion] %s\n' "$(date -u +%FT%TZ)" "$*"; }
limpiar() {
    "$PGBIN/pg_ctl" -D "$DIR" -m fast stop >/dev/null 2>&1 || true
    rm -rf "$DIR"
}
trap limpiar EXIT

INICIO=$(date +%s)
limpiar
mkdir -p "$DIR" && chmod 700 "$DIR"

ARGS=(--stanza="$STANZA" --pg1-path="$DIR" --delta --archive-mode=off)
if [[ -n "$OBJETIVO" ]]; then
    ARGS+=(--type=time "--target=$OBJETIVO" --target-action=promote)
else
    ARGS+=(--type=default)
fi
log "restaurando (${OBJETIVO:-último punto disponible})"
pgbackrest "${ARGS[@]}" restore

# En Debian/Ubuntu postgresql.conf y pg_hba.conf viven en /etc/postgresql (no en PGDATA):
# crear unos mínimos para la instancia temporal. pgBackRest ya escribió restore_command en
# postgresql.auto.conf.
[[ -f "$DIR/postgresql.conf" ]] || cat > "$DIR/postgresql.conf" <<EOF
shared_preload_libraries = 'pg_stat_statements'
unix_socket_directories = '/var/run/postgresql'
EOF
[[ -f "$DIR/pg_hba.conf" ]] || printf 'local all all peer\n' > "$DIR/pg_hba.conf"
rm -f "$DIR/postmaster.pid"

# Ajustes de la instancia temporal: puerto alterno, sin archivado, sin réplicas.
cat >> "$DIR/postgresql.auto.conf" <<EOF
port = $PUERTO
archive_mode = off
max_wal_senders = 0
hot_standby = on
shared_buffers = 1GB
listen_addresses = 'localhost'
EOF

"$PGBIN/pg_ctl" -D "$DIR" -l "$DIR/arranque.log" -w -t 3600 start
# Esperar fin de recuperación
until [[ "$(psql -p "$PUERTO" -XAtqc 'SELECT pg_is_in_recovery()' -d postgres)" == "f" ]]; do sleep 5; done

q() { psql -p "$PUERTO" -d corelana -XAtqc "$1"; }

log "verificaciones"
q "SELECT 1" >/dev/null
TABLAS=$(q "SELECT count(*) FROM pg_tables WHERE schemaname='public'")
MIGRACIONES=$(q "SELECT count(*) FROM migrations")
ULTIMA_AUDITORIA=$(q "SELECT coalesce(max(creado_en)::text,'(vacía)') FROM bitacoras_auditoria")
OUTBOX_PEND=$(q "SELECT count(*) FROM eventos_outbox WHERE publicado_en IS NULL")
log "tablas=$TABLAS migraciones=$MIGRACIONES ultima_auditoria=$ULTIMA_AUDITORIA outbox_pendientes=$OUTBOX_PEND"
[[ "$TABLAS" -gt 10 ]] || { log "FALLA: muy pocas tablas"; exit 1; }

# Integridad de negocio (activar conforme existan las tablas de cada dominio):
# - Saldos: Σ movimientos_credito por crédito = saldos_credito (tolerancia 0.00)
# - Contabilidad: Σ cargos = Σ abonos por póliza contabilizada
# - Caja: sesiones cerradas cuadran con arqueos
# Un script SQL versionado por el dominio dueño debe exponer estas consultas
# (TODO(backend): database/verificaciones/integridad.sql).
if [[ -f /srv/corelana/current/database/verificaciones/integridad.sql ]]; then
    psql -p "$PUERTO" -d corelana -X -v ON_ERROR_STOP=1 -f /srv/corelana/current/database/verificaciones/integridad.sql
fi

# Índices válidos (un índice inválido indica CREATE INDEX CONCURRENTLY fallido)
INVALIDOS=$(q "SELECT count(*) FROM pg_index WHERE NOT indisvalid")
[[ "$INVALIDOS" -eq 0 ]] || log "ADVERTENCIA: $INVALIDOS índices inválidos"

DURACION=$(( $(date +%s) - INICIO ))
log "prueba de restauración OK en ${DURACION}s (RTO observado)"
/srv/corelana/bin/backup-metricas.sh --prueba-restauracion-ok || true
