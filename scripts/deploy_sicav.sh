#!/usr/bin/env bash
#
# Deploy de producao: preflight -> build/up -> espera healthchecks.
# Nunca pula o preflight — ele e o que impede subir a stack com senha
# placeholder ou com o drive de dados fora do ar.
#
# Uso:
#   ./scripts/deploy_sicav.sh            # producao via imagens GHCR
#   ./scripts/deploy_sicav.sh --dev      # desenvolvimento/build local

set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

DEPLOY_MODE="images"
if [[ "${1:-}" == "--dev" ]]; then
    DEPLOY_MODE="build"
elif [[ "${1:-}" == "--images" ]]; then
    DEPLOY_MODE="images"
elif [[ -n "${1:-}" ]]; then
    echo "ERRO: argumento invalido: $1" >&2
    echo "Uso: scripts/deploy_sicav.sh [--images|--dev]" >&2
    exit 1
fi

# shellcheck source=scripts/lib/version.sh
source "$ROOT/scripts/lib/version.sh"

# O .env da raiz e a configuracao real de producao (senhas, porta, caminhos).
# Este script NUNCA copia .env.example.docker/.env.example para .env: isso
# sobrescreveria a configuracao ja feita no servidor. O preflight tambem exige
# um .env legivel; a checagem explicita aqui da a mensagem antes de qualquer
# build/subida.
ENV_FILE="${SICAV_ENV_FILE:-$ROOT/.env}"
if [[ ! -r "$ENV_FILE" ]]; then
    echo "ERRO: arquivo de ambiente nao encontrado/legivel: $ENV_FILE" >&2
    echo "      O deploy nao copia .env.example: use o .env ja configurado na raiz do projeto." >&2
    exit 1
fi
echo "--> Usando configuracao existente: $ENV_FILE (nao sera copiada nem alterada)"

echo "--> Preflight..."
if [[ "$DEPLOY_MODE" == "build" ]]; then
    "$ROOT/scripts/preflight.sh" --dev
else
    "$ROOT/scripts/preflight.sh"
fi

# A tag de release e criada pelo workflow tag.yml no merge em main. Busca-a
# antes de subir para que o badge do rodape reflita a versao publicada.
echo "--> Sincronizando tag de release..."
git fetch --tags --force origin >/dev/null 2>&1 || \
    echo "AVISO: nao foi possivel buscar tags; usando tags locais." >&2
_sicav_sync_app_version "$ROOT"
if [[ -n "${VISITORPASS_APP_VERSION+x}" ]]; then
    echo "--> Versao exibida no rodape: $VISITORPASS_APP_VERSION"
fi

if [[ "$DEPLOY_MODE" == "images" ]]; then
    export SICAV_APP_IMAGE="${SICAV_APP_IMAGE:-ghcr.io/defesatecnologia-lang/sicav-app:latest}"
    export SICAV_NGINX_IMAGE="${SICAV_NGINX_IMAGE:-ghcr.io/defesatecnologia-lang/sicav-nginx:latest}"
    export SICAV_DB_IMAGE="${SICAV_DB_IMAGE:-ghcr.io/defesatecnologia-lang/sicav-mysql:latest}"
    echo "--> Pull das imagens publicadas no GHCR..."
    docker compose -f "$ROOT/docker-compose.yml" pull app nginx db
    echo "--> Subida da stack usando imagens..."
    docker compose -f "$ROOT/docker-compose.yml" up -d --no-build --remove-orphans
else
    echo "--> Build local e subida da stack..."
    docker compose -f "$ROOT/docker-compose.yml" up -d --build --remove-orphans
fi

# O entrypoint grava /tmp/migration-ok somente se migrate.php terminou sem erro.
migration_ok() {
    docker compose -f "$ROOT/docker-compose.yml" exec -T app \
        test -f /tmp/migration-ok >/dev/null 2>&1
}

echo "--> Aguardando migracao e app/nginx healthy..."
for i in $(seq 1 90); do
    statuses="$(docker compose -f "$ROOT/docker-compose.yml" ps app nginx --format '{{.Service}} {{.Status}}' 2>/dev/null || true)"
    if migration_ok && [[ "$(grep -c 'healthy' <<< "$statuses")" -ge 2 ]]; then
        echo "$statuses"
        echo "OK: deploy concluido (migracao OK)."
        exit 0
    fi
    if [[ "$i" -eq 90 ]]; then
        migration_state="$(migration_ok && echo OK || echo PENDENTE_OU_FALHA)"
        echo "ERRO: app/nginx nao ficaram healthy em 180s (migracao: $migration_state)." >&2
        echo "$statuses" >&2
        docker compose -f "$ROOT/docker-compose.yml" logs app nginx --tail 50 >&2
        exit 1
    fi
    sleep 2
done
