# Stage 1: Build frontend assets dengan Node.js (tidak ikut ke image produksi)
FROM node:20-alpine AS assets

WORKDIR /app

COPY package.json package-lock.json ./
RUN npm ci

COPY . .

ARG VITE_CLOUDFLARE_TURNSTILE_SITE_KEY
RUN cp .env.example .env && \
    VITE_CLOUDFLARE_TURNSTILE_SITE_KEY="${VITE_CLOUDFLARE_TURNSTILE_SITE_KEY}" npm run build

# Stage 2: Runtime PHP 8.3 + Nginx + Supervisor
FROM php:8.3-fpm-alpine

# Install dependencies sistem (tanpa nodejs/npm)
RUN apk add --no-cache \
    nginx \
    curl \
    zip \
    unzip \
    git \
    supervisor \
    libpng-dev \
    libzip-dev \
    oniguruma-dev \
    libxml2-dev \
    tesseract-ocr \
    tesseract-ocr-data-ind \
    tesseract-ocr-data-eng \
    poppler-utils \
    zbar

# Install ekstensi PHP
RUN docker-php-ext-install \
    pdo_mysql \
    mbstring \
    exif \
    pcntl \
    bcmath \
    gd \
    opcache \
    zip

# Install Composer
COPY --from=composer:latest /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

# Cache layer vendor Composer berdasarkan composer.json & composer.lock
COPY composer.json composer.lock ./
RUN composer install --optimize-autoloader --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction

# Copy file project & hasil build Vite dari stage assets
COPY . .
COPY --from=assets /app/public/build /var/www/html/public/build

# Siapkan .env build-time & generate autoload + package discovery Laravel
RUN cp .env.example .env && \
    composer dump-autoload --optimize --no-dev --no-interaction && \
    chown -R www-data:www-data /var/www/html/storage /var/www/html/bootstrap/cache

# Copy konfigurasi Nginx dan Supervisor
COPY docker/nginx.conf /etc/nginx/nginx.conf
COPY docker/8.3/php.ini /usr/local/etc/php/conf.d/99-custom.ini
COPY docker/supervisord.conf /etc/supervisor/conf.d/supervisord.conf

EXPOSE 80

CMD ["/usr/bin/supervisord", "-c", "/etc/supervisor/conf.d/supervisord.conf"]