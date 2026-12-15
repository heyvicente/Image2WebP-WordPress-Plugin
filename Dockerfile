FROM php:8.5-cli

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        libmagickwand-dev libwebp-dev libavif-dev libjpeg-dev libpng-dev libfreetype-dev \
        git unzip subversion mariadb-client \
    && rm -rf /var/lib/apt/lists/*

RUN docker-php-ext-configure gd --with-webp --with-avif --with-jpeg --with-freetype \
    && docker-php-ext-install -j"$(nproc)" gd mysqli \
    && pecl install imagick \
    && docker-php-ext-enable imagick

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

ENV COMPOSER_ALLOW_SUPERUSER=1
