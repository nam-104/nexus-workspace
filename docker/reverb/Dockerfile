# Reverb (WebSocket) for the dev machine. The code is mounted, not copied: see the "reverb" service in docker-compose.yml.
FROM php:8.5-cli-alpine

# intl: the backend asks for it (composer.json). pcntl: a stop signal ends the connections properly.
RUN apk add --no-cache icu-libs icu-data-full \
    && apk add --no-cache --virtual .build icu-dev $PHPIZE_DEPS \
    && docker-php-ext-install intl pcntl \
    && apk del .build

USER nobody
WORKDIR /app
CMD ["php", "artisan", "reverb:start"]
