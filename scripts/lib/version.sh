#!/usr/bin/env bash
#
# Versao exibida no rodape e no manifesto de backup.
# A fonte da verdade e a tag SemVer mais recente alcancavel pelo HEAD.
# So exporta se o ambiente nao definiu VISITORPASS_APP_VERSION explicitamente,
# permitindo override manual para testes/homologacao.

_sicav_sync_app_version() {
    local root="${1:-.}"
    local tag

    if [[ -n "${VISITORPASS_APP_VERSION+x}" ]]; then
        return 0
    fi

    tag="$(git -C "$root" describe --tags --abbrev=0 \
        --match 'v[0-9]*.[0-9]*.[0-9]*' 2>/dev/null || true)"
    if [[ -z "$tag" ]]; then
        return 0
    fi

    export VISITORPASS_APP_VERSION="$tag"
}
