# Imagens fixadas por digest (sha256) para build reproduzivel.
# Para atualizar: ./scripts/pin-images.sh
FROM composer:2@sha256:5b2137f112f939a92788ceb5e55f54859d9dbf467a44037cf7760bdda949f365 AS composer

FROM php:8.6-apache@sha256:17e914da4f48db2a395f3a9e69206cd311b2d8dfdebc802477a31a69a246ecff

SHELL ["/bin/bash", "-o", "pipefail", "-c"]

LABEL maintainer="Sistema de Visitantes <dev@example.com>"
LABEL description="Sistema de Gerenciamento de Visitantes"

ARG ENVIRONMENT=production

# Aplica as atualizacoes de seguranca publicadas depois da imagem base
# (ex.: apache2 2.4.69 -> 2.4.71 e linux-libc-dev). O digest da imagem base
# continua fixado; o apt busca apenas correcoes da distro no momento do build.
RUN set -eux; \
    export DEBIAN_FRONTEND=noninteractive; \
    apt-get update; \
    apt-get upgrade -y; \
    apt-get install -y --no-install-recommends \
        libpng-dev \
        libjpeg-dev \
        libfreetype6-dev \
        libonig-dev \
        libzip-dev \
        unzip \
        git \
        curl; \
    rm -rf /var/lib/apt/lists/*

RUN set -eux; \
    docker-php-ext-configure gd --with-freetype --with-jpeg; \
    docker-php-ext-install -j"$(nproc)" \
        pdo \
        pdo_mysql \
        gd \
        zip \
        mbstring \
    && docker-php-ext-enable pdo_mysql gd zip mbstring

RUN set -eux; \
    a2enmod rewrite headers expires remoteip; \
    echo "ServerName localhost" >> /etc/apache2/apache2.conf

COPY docker/apache.conf /etc/apache2/sites-available/000-default.conf

COPY docker/php.ini /usr/local/etc/php/conf.d/custom.ini

COPY . /var/www/html/

# Imagens e icones estaticos (logos, favicons, fundos de tela) sao essenciais:
# sem eles a interface aparece quebrada. O COPY acima ja os inclui; este teste
# falha o build na hora se algum arquivo sumir (ex.: por entrada errada no
# .dockerignore), em vez de quebrar somente no servidor.
RUN set -eux; \
    for f in \
        public/imagens/favicon.ico \
        public/imagens/Logo_sicav.png \
        public/imagens/tela_fundo.png \
        public/imagens/site.webmanifest \
        public/assets/css/main.css \
        public/assets/js/main.js; do \
        test -s "/var/www/html/$f" || { echo "asset estatico ausente no build: $f" >&2; exit 1; }; \
    done; \
    echo "assets estaticos conferidos na imagem"

COPY --from=composer /usr/bin/composer /usr/local/bin/composer

RUN set -eux; \
    if [ "$ENVIRONMENT" = "production" ]; then \
        composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader; \
    else \
        composer install --no-interaction --prefer-dist; \
    fi; \
    rm -f /usr/local/bin/composer

# Node.js e testes (PHP + sintaxe JS) apenas no build de desenvolvimento.
# A imagem de producao nao leva Node/npm: isso elimina os achados de
# vulnerabilidade das dependencias npm empacotadas na imagem oficial do Node.
# O check de sintaxe JS tambem roda no workflow Tests (job Frontend).
RUN set -eux; \
    if [ "$ENVIRONMENT" != "production" ]; then \
        curl -fsSL https://deb.nodesource.com/setup_20.x | bash -; \
        apt-get install -y --no-install-recommends nodejs; \
        rm -rf /var/lib/apt/lists/*; \
        vendor/bin/phpunit; \
        find public/assets/js -name '*.js' -print0 | xargs -0 -n1 node --check; \
    fi

RUN set -eux; \
    if [ "$ENVIRONMENT" = "production" ]; then \
        rm -f /var/www/html/.env; \
        rm -rf /var/www/html/node_modules; \
        find /var/www/html -name "*.md" -delete; \
    fi

RUN set -eux; \
    groupadd --gid 1000 app && \
    useradd --uid 1000 --gid app --no-create-home --home-dir /var/www/html --shell /usr/sbin/nologin app && \
    sed -ri 's/^export APACHE_RUN_USER=.*/export APACHE_RUN_USER=app/; s/^export APACHE_RUN_GROUP=.*/export APACHE_RUN_GROUP=app/' /etc/apache2/envvars && \
    mkdir -p /var/www/html/fotos_visitantes && \
    chown -R app:app /var/www/html && \
    chmod 755 /var/www/html/fotos_visitantes

COPY docker/entrypoint.sh /usr/local/bin/docker-entrypoint.sh
RUN chmod +x /usr/local/bin/docker-entrypoint.sh

WORKDIR /var/www/html

USER app

EXPOSE 80

ENTRYPOINT ["docker-entrypoint.sh"]
CMD ["apache2-foreground"]
