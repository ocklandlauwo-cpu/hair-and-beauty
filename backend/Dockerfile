FROM php:8.4-fpm

# System dependencies + nginx + gosu
RUN apt-get update && apt-get install -y \
    libpq-dev \
    libpng-dev \
    libjpeg62-turbo-dev \
    libwebp-dev \
    libfreetype-dev \
    libzip-dev \
    libicu-dev \
    libonig-dev \
    libxml2-dev \
    curl \
    unzip \
    git \
    gosu \
    nginx \
    && rm -rf /var/lib/apt/lists/*

# PHP extensions required by Laravel + PostgreSQL; GD (JPEG/WebP/FreeType) for logo resizing and dompdf images
RUN docker-php-ext-configure gd --with-jpeg --with-webp --with-freetype \
    && docker-php-ext-install \
    pdo \
    pdo_pgsql \
    pgsql \
    mbstring \
    xml \
    ctype \
    bcmath \
    fileinfo \
    zip \
    intl \
    pcntl \
    opcache \
    gd

# OPcache — production settings
RUN { \
    echo "opcache.enable=1"; \
    echo "opcache.memory_consumption=128"; \
    echo "opcache.max_accelerated_files=10000"; \
    echo "opcache.validate_timestamps=0"; \
} > /usr/local/etc/php/conf.d/opcache-prod.ini

# Uploads (fleet documents up to 5 MB, logos): PHP's defaults (2M upload / 8M post) would reject them.
# php -S (the CLI server used by docker-start.sh) reads conf.d too.
RUN {     echo "upload_max_filesize=6M";     echo "post_max_size=8M"; } > /usr/local/etc/php/conf.d/uploads.ini

# Composer 2
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

# Copy application files — owned by www-data from the start
COPY --chown=www-data:www-data . .

# Install production dependencies as www-data (not root)
RUN gosu www-data composer install --no-dev --optimize-autoloader --no-interaction

# Ensure Laravel's runtime directories exist with correct ownership
RUN mkdir -p storage/framework/sessions \
              storage/framework/views \
              storage/framework/cache \
              storage/logs \
              bootstrap/cache \
    && chown -R www-data:www-data storage bootstrap/cache \
    && chmod -R 775 storage bootstrap/cache

# Startup script
COPY docker-start.sh /usr/local/bin/docker-start.sh
RUN chmod +x /usr/local/bin/docker-start.sh

EXPOSE 8999

ENTRYPOINT ["/usr/local/bin/docker-start.sh"]
