FROM php:8.4-cli-bookworm

# aria2 is the download engine (BitTorrent/magnet, 16 parallel connections,
# DHT, resumes). The rest are the extensions Laravel needs.
RUN apt-get update && apt-get install -y --no-install-recommends \
        aria2 \
        git \
        unzip \
        libzip-dev \
        libsqlite3-dev \
        libxml2-dev \
        libonig-dev \
        default-mysql-client \
    && docker-php-ext-install pdo_sqlite zip mbstring xml curl pcntl bcmath \
    && apt-get clean && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist

COPY . .
RUN cp .env.example .env \
    && php artisan package:discover --ansi || true \
    && composer dump-autoload --optimize --no-scripts \
    && rm -f .env \
    && mkdir -p storage/app/downloads storage/app/aria2 storage/logs database \
    && touch database/database.sqlite \
    && chown -R www-data:www-data storage database \
    && chmod -R 775 storage database

COPY docker/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh

# Parallel connections when serving finished files to a browser or
# download manager (Neat/IDM multi-connection pulls).
ENV PHP_CLI_SERVER_WORKERS=8

EXPOSE 8000 6881

ENTRYPOINT ["entrypoint.sh"]
CMD ["php", "artisan", "serve", "--host=0.0.0.0", "--port=8000"]
