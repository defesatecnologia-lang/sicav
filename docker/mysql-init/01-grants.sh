#!/bin/sh
# Grants minimos do SICAV (Fase 2.7) — executado UMA vez pelo entrypoint do
# MySQL apenas em datadir vazio (/docker-entrypoint-initdb.d).
#
# - Usuario da aplicacao (VISITORPASS_DB_USER): apenas SELECT/INSERT/UPDATE/
#   DELETE no schema. Sem CREATE/DROP/ALTER/TRIGGER em runtime.
# - Usuario de migracao (VISITORPASS_DB_MIGRATION_USER, padrao "migracao"):
#   DML + DDL do schema, usado por docker/migrate.php no boot do app.
#
# Instalacoes existentes (datadir nao vazio) NAO executam este script:
# aplicar manualmente o SQL equivalente (ver docs/ROTEIRO-CORRECOES-VISITANTES.md).
set -eu

DB_NAME="${VISITORPASS_DB_NAME:-visitorpass}"
APP_USER="${VISITORPASS_DB_USER:-vpuser}"
MIG_USER="${VISITORPASS_DB_MIGRATION_USER:-migracao}"
MIG_PASS="${VISITORPASS_DB_MIGRATION_PASS:-}"

if [ -z "$MIG_PASS" ]; then
    echo "AVISO: VISITORPASS_DB_MIGRATION_PASS nao definida; usuario de migracao nao criado." >&2
    exit 0
fi

# Escapa o valor para literal SQL entre aspas simples.
escape_sql() {
    printf '%s' "$1" | sed "s/\\\\/\\\\\\\\/g; s/'/\\\\'/g"
}

MIG_PASS_ESC="$(escape_sql "$MIG_PASS")"

export MYSQL_PWD="${MYSQL_ROOT_PASSWORD:-}"
mysql --user=root <<SQL
CREATE USER IF NOT EXISTS '${MIG_USER}'@'%' IDENTIFIED BY '${MIG_PASS_ESC}';
ALTER USER '${MIG_USER}'@'%' IDENTIFIED BY '${MIG_PASS_ESC}';
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, DROP, ALTER, INDEX, REFERENCES, TRIGGER
    ON \`${DB_NAME}\`.* TO '${MIG_USER}'@'%';
REVOKE ALL PRIVILEGES ON \`${DB_NAME}\`.* FROM '${APP_USER}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${DB_NAME}\`.* TO '${APP_USER}'@'%';
FLUSH PRIVILEGES;
SQL

echo "Grants SICAV aplicados: ${APP_USER} (DML) e ${MIG_USER} (DDL) em ${DB_NAME}."
