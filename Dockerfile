FROM php:8.4-apache-bookworm
RUN apt-get update && apt-get install -y --no-install-recommends \
    git unzip libicu-dev libpng-dev libjpeg62-turbo-dev libfreetype6-dev libzip-dev libonig-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j"$(nproc)" gd intl pdo_mysql bcmath zip opcache \
    && a2enmod rewrite headers \
    && rm -rf /var/lib/apt/lists/*
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
COPY docker/apache.conf /etc/apache2/sites-available/000-default.conf
COPY docker/php.ini /usr/local/etc/php/conf.d/patitas.ini
WORKDIR /var/www/html
COPY composer.json composer.lock ./
COPY web/ web/
COPY recipes/ recipes/
RUN COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --no-interaction --prefer-dist --no-progress
COPY config/ config/
COPY data/ data/
COPY scripts/ scripts/
COPY docker/settings.php web/sites/default/settings.php
RUN install -d -o www-data -g www-data web/sites/default/files private \
    && chmod 0444 web/sites/default/settings.php
