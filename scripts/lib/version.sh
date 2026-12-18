#!/usr/bin/env bash
#
# Versao exibida no rodape e no manifesto de backup.
# A fonte da verdade e a tag SemVer mais recente alcancavel pelo HEAD.
# Um override nao vazio e preservado para testes/homologacao. Valores vazios
# equivalem a nao configurados, como no appEnv() e na interpolacao do Compose.

_sicav_sync_app_version() {
    local root="${1:-.}"
    local tag

    if [[ -n "${VISITORPASS_APP_VERSION:-}" ]]; then
        return 0
    fi

    tag="$(git -C "$root" describe --tags --abbrev=0 \
        --match 'v[0-9]*.[0-9]*.[0-9]*' 2>/dev/null || true)"
    if [[ -z "$tag" ]]; then
        return 0
    fi

    export VISITORPASS_APP_VERSION="$tag"
}
