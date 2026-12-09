# =========================================================
# STAGE 1: BUILD FRONTEND ASSETS
# =========================================================
FROM node:20-alpine AS assets

WORKDIR /app

COPY package.json package-lock.json ./
RUN npm ci

COPY . .

ARG VITE_CLOUDFLARE_TURNSTILE_SITE_KEY
ARG VITE_REVERB_HOST=cofe-job.cicd.my.id
ARG VITE_REVERB_PORT=8083
ARG VITE_REVERB_SCHEME=https

RUN cp .env.example .env && \
    sed -i "s|^VITE_REVERB_HOST=.*|VITE_REVERB_HOST=${VITE_REVERB_HOST}|" .env && \
    sed -i "s|^VITE_REVERB_PORT=.*|VITE_REVERB_PORT=${VITE_REVERB_PORT}|" .env && \
    sed -i "s|^VITE_REVERB_SCHEME=.*|VITE_REVERB_SCHEME=${VITE_REVERB_SCHEME}|" .env && \
    VITE_CLOUDFLARE_TURNSTILE_SITE_KEY="${VITE_CLOUDFLARE_TURNSTILE_SITE_KEY}" npm run build


# =========================================================
# STAGE 2: PHP 8.3 + NGINX + SUPERVISOR
# =========================================================
FROM php:8.3-fpm-alpine

# Runtime dependencies
RUN apk add --no-cache \
    nginx \
    curl \
    zip \
    unzip \
    git \
    supervisor \
    tesseract-ocr \
    tesseract-ocr-data-ind \
    tesseract-ocr-data-eng \
    poppler-utils \
    zbar \
    libpng \
    libjpeg-turbo \
    freetype \
    libzip \
    oniguruma \
    libxml2

# Build dependencies dan ekstensi PHP
RUN apk add --no-cache --virtual .build-deps \
    $PHPIZE_DEPS \
    libpng-dev \
    libjpeg-turbo-dev \
    freetype-dev \
    libzip-dev \
    oniguruma-dev \
    libxml2-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j"$(nproc)" \
        pdo_mysql \
        mbstring \
        exif \
        pcntl \
        bcmath \
        gd \
        opcache \
        zip \
    && apk del .build-deps

# Composer
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

ENV COMPOSER_ALLOW_SUPERUSER=1

WORKDIR /var/www/html

# Install dependency Composer tanpa menjalankan script dahulu
COPY composer.json composer.lock ./

RUN composer install \
    --optimize-autoloader \
    --no-dev \
    --no-scripts \
    --no-autoloader \
    --prefer-dist \
    --no-interaction

# Copy source code dan frontend assets
COPY . .

# Pastikan Laravel menggunakan asset hasil build produksi
RUN rm -f public/hot

COPY --from=assets /app/public/build /var/www/html/public/build

# Siapkan konfigurasi Laravel dan direktori runtime
RUN cp .env.example .env && \
    mkdir -p \
        storage/app/private \
        storage/app/public \
        storage/app/firebase \
        storage/framework/cache \
        storage/framework/sessions \
        storage/framework/views \
        storage/logs \
        bootstrap/cache \
        /run/nginx \
        /var/log/supervisor && \
    composer dump-autoload \
        --optimize \
        --no-dev \
        --no-interaction && \
    chown -R www-data:www-data \
        /var/www/html/storage \
        /var/www/html/bootstrap/cache

# Konfigurasi server
COPY docker/nginx.conf /etc/nginx/nginx.conf
COPY docker/8.3/php.ini /usr/local/etc/php/conf.d/99-custom.ini
COPY docker/supervisord.conf /etc/supervisor/conf.d/supervisord.conf

EXPOSE 80 8080

# Supervisor menjadi proses utama container
CMD ["/usr/bin/supervisord", "-c", "/etc/supervisor/conf.d/supervisord.conf"]