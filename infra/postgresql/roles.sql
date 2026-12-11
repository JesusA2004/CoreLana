-- =============================================================================
-- CoreLana — roles y privilegios de PRODUCCIÓN (ejecuta un DBA como superusuario).
-- Contraseñas: placeholders; definir con \password o desde el gestor de secretos.
-- =============================================================================

-- Dueño del esquema: solo lo usa el paso de migraciones (host designado).
CREATE ROLE corelana_migraciones LOGIN PASSWORD 'CAMBIAR';
ALTER ROLE corelana_migraciones SET lock_timeout = '5s';          -- DDL nunca espera indefinidamente
ALTER ROLE corelana_migraciones SET statement_timeout = 0;

-- Aplicación web + colas: DML, sin DDL.
CREATE ROLE corelana LOGIN PASSWORD 'CAMBIAR';
ALTER ROLE corelana SET statement_timeout = '30s';
ALTER ROLE corelana SET lock_timeout = '10s';
ALTER ROLE corelana SET idle_in_transaction_session_timeout = '60s';

-- Reportes (solo réplica): lectura, tiempos largos acotados.
CREATE ROLE corelana_reportes LOGIN PASSWORD 'CAMBIAR';
ALTER ROLE corelana_reportes SET default_transaction_read_only = on;
ALTER ROLE corelana_reportes SET statement_timeout = '15min';
ALTER ROLE corelana_reportes SET work_mem = '128MB';

-- Monitoreo (postgres_exporter / pgbouncer_exporter)
CREATE ROLE corelana_monitor LOGIN PASSWORD 'CAMBIAR' IN ROLE pg_monitor;

-- Replicación física
CREATE ROLE replicador LOGIN REPLICATION PASSWORD 'CAMBIAR';

-- Respaldo (pgBackRest se conecta como postgres local por socket; no requiere rol extra).

CREATE DATABASE corelana OWNER corelana_migraciones;
\connect corelana

CREATE EXTENSION IF NOT EXISTS postgis;
CREATE EXTENSION IF NOT EXISTS citext;
CREATE EXTENSION IF NOT EXISTS pg_trgm;
CREATE EXTENSION IF NOT EXISTS btree_gist;
CREATE EXTENSION IF NOT EXISTS pg_stat_statements;

REVOKE ALL ON DATABASE corelana FROM PUBLIC;
GRANT CONNECT ON DATABASE corelana TO corelana, corelana_reportes, corelana_monitor;
GRANT USAGE ON SCHEMA public TO corelana, corelana_reportes;

-- Objetos creados por las migraciones (rol corelana_migraciones):
ALTER DEFAULT PRIVILEGES FOR ROLE corelana_migraciones IN SCHEMA public
    GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO corelana;
ALTER DEFAULT PRIVILEGES FOR ROLE corelana_migraciones IN SCHEMA public
    GRANT USAGE, SELECT, UPDATE ON SEQUENCES TO corelana;
ALTER DEFAULT PRIVILEGES FOR ROLE corelana_migraciones IN SCHEMA public
    GRANT EXECUTE ON FUNCTIONS TO corelana;
ALTER DEFAULT PRIVILEGES FOR ROLE corelana_migraciones IN SCHEMA public
    GRANT SELECT ON TABLES TO corelana_reportes;

-- NOTA: la inmutabilidad (trigger corelana_prohibir_modificacion) sigue aplicando aunque
-- "corelana" tenga UPDATE/DELETE. Se puede endurecer revocando UPDATE/DELETE por tabla en las
-- tablas inmutables (movimientos_*, partidas_contables, recibos, bitacoras_auditoria).
-- NOTA: los comandos de mantenimiento que crean particiones (corelana:auditoria:particiones)
-- hacen DDL: ejecutarlos con DB_USERNAME=corelana_migraciones o conceder la propiedad de la
-- tabla particionada a un rol de mantenimiento. Decisión pendiente (docs/postgresql.md).

-- PgBouncer auth_query (evita duplicar hashes en userlist.txt)
CREATE ROLE pgbouncer_auth LOGIN PASSWORD 'CAMBIAR';
CREATE SCHEMA IF NOT EXISTS pgbouncer AUTHORIZATION pgbouncer_auth;
CREATE OR REPLACE FUNCTION pgbouncer.obtener_credenciales(p_usuario text)
RETURNS TABLE (usename name, passwd text)
LANGUAGE sql SECURITY DEFINER SET search_path = pg_catalog AS $$
    SELECT rolname, rolpassword FROM pg_authid
     WHERE rolname = p_usuario AND rolcanlogin AND rolname NOT IN ('postgres', 'replicador');
$$;
REVOKE ALL ON FUNCTION pgbouncer.obtener_credenciales(text) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION pgbouncer.obtener_credenciales(text) TO pgbouncer_auth;
