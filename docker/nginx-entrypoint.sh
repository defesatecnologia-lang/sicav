#!/bin/sh
set -eu

# Certificado TLS do container (Fase 2.2):
# - Se TLS_CERT_PEM/TLS_KEY_PEM estiverem definidos no ambiente (via .env),
#   eles sao gravados no tmpfs /etc/nginx/tls.
# - Senao, gera um certificado autoassinado descartavel (tmpfs, some no
#   recreate do container) apenas para nao trafegar em claro na rede interna;
#   para producao distribua um certificado real via as variaveis acima.
TLS_DIR="/etc/nginx/tls"
mkdir -p "$TLS_DIR"

if [ -n "${TLS_CERT_PEM:-}" ] && [ -n "${TLS_KEY_PEM:-}" ]; then
    # '%b' interpreta \n escapados no .env (PEM em uma linha so).
    printf '%b\n' "$TLS_CERT_PEM" > "$TLS_DIR/tls.crt"
    printf '%b\n' "$TLS_KEY_PEM" > "$TLS_DIR/tls.key"
    chmod 644 "$TLS_DIR/tls.crt"
    chmod 600 "$TLS_DIR/tls.key"
elif [ ! -s "$TLS_DIR/tls.crt" ] || [ ! -s "$TLS_DIR/tls.key" ]; then
    CN="${TLS_CERT_CN:-sicav}"
    openssl req -x509 -nodes -newkey rsa:2048 -sha256 -days 825 \
        -keyout "$TLS_DIR/tls.key" -out "$TLS_DIR/tls.crt" \
        -subj "/CN=$CN" \
        -addext "subjectAltName=DNS:localhost,DNS:$CN,IP:127.0.0.1" >/dev/null 2>&1
    chmod 644 "$TLS_DIR/tls.crt"
    chmod 600 "$TLS_DIR/tls.key"
    echo "nginx: certificado TLS autoassinado gerado (CN=$CN, tmpfs)"
fi

exec /docker-entrypoint.sh nginx -g 'daemon off;'
