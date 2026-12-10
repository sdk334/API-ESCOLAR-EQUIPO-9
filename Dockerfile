FROM php:8.4-fpm-alpine AS api
RUN apk add --no-cache libpq fcgi \
    && apk add --no-cache --virtual .build-deps $PHPIZE_DEPS libpq-dev \
    && docker-php-ext-install -j2 pdo_pgsql \
    && apk del .build-deps
WORKDIR /srv/schoolhub
COPY api ./api
COPY deploy/php/router.php deploy/php/seed.php ./
COPY deploy/php/zz-schoolhub.conf /usr/local/etc/php-fpm.d/zz-schoolhub.conf
COPY deploy/php/schoolhub.ini /usr/local/etc/php/conf.d/schoolhub.ini
USER 82:82
EXPOSE 9000

FROM postgres:16-alpine AS postgres-local
LABEL org.opencontainers.image.title="SchoolHub PostgreSQL local"

FROM nginxinc/nginx-unprivileged:1.28-alpine AS gateway
ENV NGINX_ENTRYPOINT_LOCAL_RESOLVERS=1
COPY deploy/nginx/default.conf.template /etc/nginx/templates/default.conf.template
COPY index.html /usr/share/nginx/html/
COPY css /usr/share/nginx/html/css
COPY js /usr/share/nginx/html/js
COPY docs/openapi.json /usr/share/nginx/html/openapi.json

