# Runner for the real-world integration suite (tests/Integration). Same PHP version and
# extensions as production, plus the CLI tools the tests use. See docs/v2/integration-tests.md.
FROM php:8.4-cli

RUN apt-get update && apt-get install -y --no-install-recommends \
        git unzip ca-certificates postgresql-client \
        libpq-dev libzip-dev libicu-dev libpng-dev libjpeg62-turbo-dev libwebp-dev libfreetype6-dev librdkafka-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install -j"$(nproc)" pdo_pgsql gd exif intl bcmath zip pcntl \
    && pecl install rdkafka redis && docker-php-ext-enable rdkafka redis \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
RUN echo 'memory_limit=1G' > /usr/local/etc/php/conf.d/ci.ini

WORKDIR /app

# Dependencies first, so code changes reuse the cached layer.
COPY composer.json composer.lock ./
RUN composer install --no-interaction --no-progress --prefer-dist --no-scripts --no-autoloader

COPY . .
# Settings come from the environment and phpunit.integration.xml; an empty .env avoids dotenv warnings.
RUN touch .env && composer dump-autoload --no-scripts && php artisan package:discover --ansi
