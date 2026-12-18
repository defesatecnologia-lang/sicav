#!/usr/bin/env bash
#
# Deploy de producao: preflight -> build/up -> espera healthchecks.
# Nunca pula o preflight — ele e o que impede subir a stack com senha
# placeholder ou com o drive de dados fora do ar.
#
# Uso:
#   ./scripts/deploy_sicav.sh            # producao via imagens GHCR (somente o app)
#   ./scripts/deploy_sicav.sh --with-infra
#                                        # producao incluindo nginx e banco
#                                        # (primeira subida ou mudanca nas
#                                        # imagens de infraestrutura/digests)
#   ./scripts/deploy_sicav.sh --dev      # desenvolvimento/build local

set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

DEPLOY_MODE="images"
WITH_INFRA=0
for arg in "$@"; do
    case "$arg" in
        --dev) DEPLOY_MODE="build" ;;
        --images) DEPLOY_MODE="images" ;;
        --with-infra) WITH_INFRA=1 ;;
        *)
            echo "ERRO: argumento invalido: $arg" >&2
            echo "Uso: scripts/deploy_sicav.sh [--images] [--with-infra] [--dev]" >&2
            exit 1
            ;;
    esac
done
# Servicos que devem ficar healthy ao final do deploy. Na rotina padrao
# somente o app e atualizado (nginx/banco intocados); com --with-infra
# a stack inteira e atualizada.
SERVICES=(app nginx)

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
    if [[ "$WITH_INFRA" == "1" ]]; then
        echo "--> Pull de todas as imagens publicadas no GHCR (app, nginx, db)..."
        docker compose -f "$ROOT/docker-compose.yml" pull app nginx db
        echo "--> Subida da stack usando imagens..."
        docker compose -f "$ROOT/docker-compose.yml" up -d --no-build --remove-orphans
    else
        echo "--> Rotina: pull e subida somente do app (nginx e banco intocados)..."
        echo "    Primeira subida neste servidor ou mudanca em nginx/MySQL: rode com --with-infra."
        docker compose -f "$ROOT/docker-compose.yml" pull app
        docker compose -f "$ROOT/docker-compose.yml" up -d --no-build app
        SERVICES=(app)
    fi
else
    echo "--> Build local e subida da stack..."
    docker compose -f "$ROOT/docker-compose.yml" up -d --build --remove-orphans
fi

# O entrypoint grava /tmp/migration-ok somente se migrate.php terminou sem erro.
migration_ok() {
    docker compose -f "$ROOT/docker-compose.yml" exec -T app \
        test -f /tmp/migration-ok >/dev/null 2>&1
}

HEALTHY_NEEDED="${#SERVICES[@]}"
echo "--> Aguardando migracao e ${SERVICES[*]} healthy..."
for i in $(seq 1 90); do
    statuses="$(docker compose -f "$ROOT/docker-compose.yml" ps "${SERVICES[@]}" --format '{{.Service}} {{.Status}}' 2>/dev/null || true)"
    if migration_ok && [[ "$(grep -c 'healthy' <<< "$statuses")" -ge "$HEALTHY_NEEDED" ]]; then
        echo "$statuses"
        echo "OK: deploy concluido (migracao OK)."
        exit 0
    fi
    if [[ "$i" -eq 90 ]]; then
        migration_state="$(migration_ok && echo OK || echo PENDENTE_OU_FALHA)"
        echo "ERRO: ${SERVICES[*]} nao ficaram healthy em 180s (migracao: $migration_state)." >&2
        echo "$statuses" >&2
        docker compose -f "$ROOT/docker-compose.yml" logs "${SERVICES[@]}" --tail 50 >&2
        exit 1
    fi
    sleep 2
done
