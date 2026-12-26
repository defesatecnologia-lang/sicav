#!/usr/bin/env bash
#
# Preflight de deploy do SICAV.
#
# Recusa configuracoes inseguras (ambiente de dev, senhas placeholder/fracas)
# e garante que banco/fotos estao em /mnt/sstv-sicav, ponto de montagem do
# RAID6 (os backups ficam em BACKUP_DIR, outro drive montado) — sem isso o
# Docker cria as pastas no disco raiz e os dados vao parar no lugar errado.
#
# Uso:
#   ./scripts/preflight.sh            # modo producao (rigoroso)
#   ./scripts/preflight.sh --dev      # apenas para testes locais
#   SICAV_ENV_FILE=/caminho/.env ./scripts/preflight.sh
#
# Requer: docker compose, findmnt (util-linux).

set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

# shellcheck source=scripts/lib/env-loader.sh
source "$ROOT/scripts/lib/env-loader.sh"

DEV_MODE=0
case "${1:-}" in
    '') ;;
    --dev) DEV_MODE=1 ;;
    -h|--help)
        echo "uso: $0 [--dev]"
        exit 0
        ;;
    *)
        echo "ERRO: argumento desconhecido: $1" >&2
        echo "uso: $0 [--dev]" >&2
        exit 1
        ;;
esac

ENV_FILE="${SICAV_ENV_FILE:-$ROOT/.env}"
if [[ ! -r "$ENV_FILE" ]]; then
    echo "ERRO: arquivo de ambiente nao encontrado/legivel: $ENV_FILE" >&2
    echo "      Copie .env.example.docker para .env e preencha os valores." >&2
    exit 1
fi
_sicav_load_env "$ENV_FILE"

fail() {
    echo "ERRO: $*" >&2
    exit 1
}
warn() {
    echo "AVISO: $*" >&2
}

echo "--> Preflight do deploy (arquivo: $ENV_FILE)"

# ---------------------------------------------------------------------------
# 1. Ambiente e credenciais
# ---------------------------------------------------------------------------
if [[ "$DEV_MODE" -eq 1 ]]; then
    warn "modo --dev: checagens de producao e guarda de mount desativadas."
    warn "         NAO usar este modo em um servidor de producao."
else
    APP_ENV="${APP_ENV:-production}"
    [[ "$APP_ENV" == "production" ]] || \
        fail "APP_ENV deve ser 'production' no deploy (atual: '$APP_ENV'). Use .env.example.docker como base."

    PLACEHOLDERS='troque-esta-senha|troque-esta-senha-root|troque-esta-senha-migracao|visitorpassword|changeme|password|secret|admin|123456'
    for var in VISITORPASS_DB_PASS MYSQL_ROOT_PASSWORD VISITORPASS_DB_MIGRATION_PASS; do
        value="${!var:-}"
        [[ -n "$value" ]] || fail "$var nao definida no .env."
        if printf '%s' "$value" | grep -Eqi "^(${PLACEHOLDERS})$"; then
            fail "$var ainda esta com valor placeholder/fraco — gere uma senha longa e aleatoria."
        fi
        if [[ "${#value}" -lt 12 ]]; then
            fail "$var tem ${#value} caracteres; o minimo e 12."
        fi
    done

    if [[ "${VISITORPASS_DB_PASS:-}" == "${MYSQL_ROOT_PASSWORD:-}" ]]; then
        fail "VISITORPASS_DB_PASS e MYSQL_ROOT_PASSWORD nao podem ser iguais."
    fi
    if [[ "${VISITORPASS_DB_MIGRATION_PASS:-}" == "${VISITORPASS_DB_PASS:-}" || "${VISITORPASS_DB_MIGRATION_PASS:-}" == "${MYSQL_ROOT_PASSWORD:-}" ]]; then
        fail "VISITORPASS_DB_MIGRATION_PASS deve ser diferente das demais senhas do banco."
    fi

    # Senha inicial do admin: obrigatoria apenas para o primeiro boot do banco.
    ADMIN_INITIAL="${VISITORPASS_ADMIN_INITIAL_PASSWORD:-}"
    [[ -n "$ADMIN_INITIAL" ]] || \
        fail "VISITORPASS_ADMIN_INITIAL_PASSWORD nao definida no .env (usada apenas no primeiro boot)."
    if printf '%s' "$ADMIN_INITIAL" | grep -Eqi "^(${PLACEHOLDERS}|admin@2026temp!|supervisor@2026temp!)$"; then
        fail "VISITORPASS_ADMIN_INITIAL_PASSWORD ainda esta com valor placeholder/fraco."
    fi
    if [[ "${#ADMIN_INITIAL}" -lt 12 ]]; then
        fail "VISITORPASS_ADMIN_INITIAL_PASSWORD tem ${#ADMIN_INITIAL} caracteres; o minimo e 12."
    fi

    # Backup: destino remoto e GPG obrigatorios em producao.
    for var in BACKUP_GPG_RECIPIENT BACKUP_REMOTE; do
        value="${!var:-}"
        [[ -n "$value" ]] || fail "$var nao definida no .env — backup local no mesmo drive nao e aceito em producao."
        if printf '%s' "$value" | grep -Eqi "^(${PLACEHOLDERS}|troque-esta-senha-.*|.*@outro-host:.*)$"; then
            fail "$var ainda esta com valor placeholder."
        fi
    done
    echo "    Backup remoto: ${BACKUP_REMOTE} (restore de teste obrigatorio antes do go-live)"

    NGINX_PORT="${NGINX_PORT:-3001}"
    if [[ ! "$NGINX_PORT" =~ ^[0-9]+$ ]] || (( NGINX_PORT < 1 || NGINX_PORT > 65535 )); then
        fail "NGINX_PORT invalida: '$NGINX_PORT'."
    fi

    TLS_PORT="${TLS_PORT:-3000}"
    if [[ ! "$TLS_PORT" =~ ^[0-9]+$ ]] || (( TLS_PORT < 1 || TLS_PORT > 65535 )); then
        fail "TLS_PORT invalida: '$TLS_PORT'."
    fi
    if [[ "$TLS_PORT" == "$NGINX_PORT" ]]; then
        fail "TLS_PORT e NGINX_PORT devem ser portas diferentes."
    fi

    # Assets estaticos: logos, icones e fundos vem do COPY do Dockerfile (estao
    # dentro da imagem). Uma copia parcial do projeto no servidor — checkout,
    # rsync ou git incompleto — ja deixou a interface sem imagens em producao.
    # Confere os arquivos no checkout antes de buildar.
    for f in public/imagens/favicon.ico public/imagens/Logo_sicav.png \
             public/imagens/tela_fundo.png public/assets/css/main.css; do
        [[ -s "$ROOT/$f" ]] || \
            fail "arquivo estatico ausente no diretorio do projeto: $f — a copia do repositorio esta incompleta?"
    done
fi

# ---------------------------------------------------------------------------
# 2. Guarda do drive de dados (/mnt/sstv-sicav)
# ---------------------------------------------------------------------------
DATA_ROOT="/mnt/sstv-sicav"

check_data_dir() {
    local label="$1" dir="$2" expected_uid="$3" mountpoint owner

    [[ -d "$dir" ]] || fail "$label ($dir) nao existe. Monte o RAID6 antes de subir a stack; nao crie a pasta manualmente no disco raiz."

    mountpoint="$(findmnt -T "$dir" -n -o TARGET 2>/dev/null || true)"
    [[ -n "$mountpoint" ]] || fail "Nao foi possivel determinar o ponto de montagem de $dir."
    [[ "$mountpoint" != "/" ]] || \
        fail "$label ($dir) esta no filesystem raiz (montado em '/'). O RAID6 nao foi montado — aborte o deploy."

    owner="$(stat -c '%u:%g' "$dir" 2>/dev/null || echo '?')"
    if [[ "$owner" != "$expected_uid:$expected_uid" ]]; then
        fail "$label ($dir) pertence a $owner, esperado $expected_uid:$expected_uid. Corrija com: sudo chown -R $expected_uid:$expected_uid $dir"
    fi

    echo "    $label: $dir (mount: $mountpoint, owner: $owner)"
}

if [[ "$DEV_MODE" -eq 1 ]]; then
    echo "--> Guarda de mount: pulada (--dev)"
else
    echo "--> Verificando drive de dados..."
    command -v findmnt >/dev/null || fail "findmnt (util-linux) nao encontrado."

    root_mount="$(findmnt -T "$DATA_ROOT" -n -o TARGET 2>/dev/null || true)"
    [[ -n "$root_mount" && "$root_mount" != "/" ]] || \
        fail "$DATA_ROOT nao e um ponto de montagem. Monte o RAID6 antes do deploy — aborte se os dados cairem no disco raiz."

    DB_DATA_DIR="${DB_DATA_DIR:-$DATA_ROOT/banco}"
    FOTOS_DIR="${FOTOS_DIR:-$DATA_ROOT/fotos}"
    BACKUP_DIR="${BACKUP_DIR:-/mnt/sstv-dados/backup-sistemas/Sicav}"
    check_data_dir "banco"  "$DB_DATA_DIR" 999
    check_data_dir "fotos"  "$FOTOS_DIR" 1000

    for dir in "$DB_DATA_DIR" "$FOTOS_DIR"; do
        [[ -d "$dir" ]] || fail "Pasta de dados nao existe: $dir. Crie-a dentro de $DATA_ROOT antes do deploy."
        dir_mount="$(findmnt -T "$dir" -n -o TARGET 2>/dev/null || true)"
        [[ "$dir_mount" == "$root_mount" ]] || \
            fail "$dir nao esta em $DATA_ROOT (mount: ${dir_mount:-indefinido}). Banco e fotos devem ficar no mesmo RAID6."
    done

    # Backups ficam fora do RAID6 de dados, mas tambem nao podem cair no
    # filesystem raiz: exige pasta existente sobre algum mount nao-raiz.
    [[ -d "$BACKUP_DIR" ]] || fail "Pasta de backup nao existe: $BACKUP_DIR. Crie-a no drive de backup antes do deploy."
    backup_mount="$(findmnt -T "$BACKUP_DIR" -n -o TARGET 2>/dev/null || true)"
    [[ -n "$backup_mount" && "$backup_mount" != "/" ]] || \
        fail "BACKUP_DIR ($BACKUP_DIR) esta no filesystem raiz (mount: ${backup_mount:-indefinido}). Monte o drive de backup antes do deploy."
    echo "    backup: $BACKUP_DIR (mount: $backup_mount)"
    echo "    Banco e fotos em $root_mount"
fi

# ---------------------------------------------------------------------------
# 3. Compose valida
# ---------------------------------------------------------------------------
echo "--> Validando docker-compose.yml..."
command -v docker >/dev/null || fail "docker nao encontrado no PATH."
docker compose -f "$ROOT/docker-compose.yml" config --quiet || fail "docker compose config falhou — corrija o .env e tente novamente."

echo "OK: preflight concluido."
