#!/usr/bin/env bash
# Inicialización del contenedor PostgreSQL de DESARROLLO (solo corre con volumen vacío).
# Producción: roles y bases se crean con infra/postgresql/roles.sql por un DBA.
set -euo pipefail

psql -v ON_ERROR_STOP=1 --username "$POSTGRES_USER" --dbname postgres <<-SQL
    CREATE ROLE corelana LOGIN PASSWORD '${CORELANA_DB_PASSWORD}';
    CREATE ROLE corelana_reportes LOGIN PASSWORD '${CORELANA_REPORTES_PASSWORD}';
    CREATE ROLE corelana_monitor LOGIN PASSWORD 'CAMBIAR_monitor' IN ROLE pg_monitor;
    ALTER ROLE corelana_reportes SET statement_timeout = '15min';
    ALTER ROLE corelana_reportes SET default_transaction_read_only = on;
    CREATE DATABASE corelana OWNER corelana;
    CREATE DATABASE corelana_testing OWNER corelana;
SQL

for db in corelana corelana_testing; do
    psql -v ON_ERROR_STOP=1 --username "$POSTGRES_USER" --dbname "$db" <<-SQL
        CREATE EXTENSION IF NOT EXISTS postgis;
        CREATE EXTENSION IF NOT EXISTS citext;
        CREATE EXTENSION IF NOT EXISTS pg_trgm;
        CREATE EXTENSION IF NOT EXISTS btree_gist;
        CREATE EXTENSION IF NOT EXISTS pg_stat_statements;
        GRANT CONNECT ON DATABASE $db TO corelana_reportes, corelana_monitor;
        ALTER DEFAULT PRIVILEGES FOR ROLE corelana IN SCHEMA public GRANT SELECT ON TABLES TO corelana_reportes;
SQL
done
