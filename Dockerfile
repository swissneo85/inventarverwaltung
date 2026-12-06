# ============================================
# Inventarverwaltung - Production Dockerfile
# ============================================
# Baut alles in einem Stage (funktioniert zuverlässig)
# Kein Multi-Stage — vermeidet Build-Probleme

FROM php:8.4-fpm-alpine

# PHP2Shell: Build abbrechen, falls das Basis-Image älter als 8.4.28 ist
RUN php -r 'exit(version_compare(PHP_VERSION, "8.4.28", "<") ? 1 : 0);' \
    || (echo "PHP $(php -r 'echo PHP_VERSION;') ist zu alt, mindestens 8.4.28 nötig" && exit 1)

ARG APP_VERSION=dev

# Install dependencies
RUN apk add --no-cache nginx sqlite sqlite-dev curl supervisor nodejs npm git unzip zip libzip-dev \
    && docker-php-ext-install pdo_sqlite pdo_mysql zip

# Imagick mit JPEG, HEIC und WebP: verkleinerte Fotos für Claude (MCP fotos-anzeigen).
# Build bricht ab, wenn JPEG oder HEIC fehlen.
RUN apk add --no-cache imagemagick imagemagick-jpeg imagemagick-heic imagemagick-webp \
    && apk add --no-cache --virtual .imagick-build $PHPIZE_DEPS imagemagick-dev \
    && pecl install imagick \
    && docker-php-ext-enable imagick \
    && apk del .imagick-build \
    && php -r '$f = Imagick::queryFormats(); exit(in_array("JPEG", $f) && in_array("HEIC", $f) ? 0 : 1);' \
    || (echo "Imagick ohne JPEG- oder HEIC-Unterstützung" && exit 1)

# Install Composer
RUN curl -sS https://getcomposer.org/installer | php -- --install-dir=/usr/local/bin --filename=composer

WORKDIR /var/www/html

# Copy backend
COPY backend/ .

# Create .env file directly (not from gitignored file)
RUN cat > /var/www/html/.env <<'EOF'
APP_NAME=Inventarverwaltung
APP_ENV=production
APP_KEY=
APP_DEBUG=false
APP_URL=http://localhost:3004
FRONTEND_URL=http://localhost:3004
DB_CONNECTION=sqlite
DB_DATABASE=/app/data/database.sqlite
SESSION_DRIVER=file
SESSION_LIFETIME=120
CACHE_DRIVER=file
QUEUE_CONNECTION=sync
LOG_CHANNEL=errorlog
LOG_LEVEL=warning
EOF
RUN echo "APP_VERSION=${APP_VERSION}" >> /var/www/html/.env

# Build frontend
COPY frontend/package.json /tmp/frontend/package.json
RUN cd /tmp/frontend && npm install && mkdir -p /var/www/html/public
COPY frontend/ /tmp/frontend/
RUN cd /tmp/frontend && echo "VITE_APP_VERSION=${APP_VERSION}" > .env && npm run build && cp -r dist/* /var/www/html/public/

# Permissions VOR composer install (bootstrap/cache muss existieren)
RUN mkdir -p storage/logs storage/framework/cache storage/framework/sessions storage/framework/views bootstrap/cache /app/data /run/php \
    && chmod -R 777 /var/www/html/storage /var/www/html/bootstrap/cache /app/data

# Install PHP dependencies (Laravel braucht post-autoload-dump!)
RUN composer install --no-dev --ignore-platform-reqs --no-interaction \
    && composer dump-autoload --optimize

# Create DB
RUN touch /app/data/database.sqlite && chmod 666 /app/data/database.sqlite

# Symlinks für PHP-FPM (arbeitet aus /var/www/html/public)
RUN ln -s /var/www/html/routes /var/www/html/public/routes \
    && ln -s /var/www/html/storage/app/public /var/www/html/public/storage

# Copy configs
COPY docker/nginx.conf /etc/nginx/default.conf.template
COPY docker/php-upload.ini /usr/local/etc/php/conf.d/upload.ini
COPY docker/supervisor.conf /etc/supervisord.conf
COPY docker/start.sh /start.sh
RUN chmod +x /start.sh

EXPOSE 80
CMD ["/start.sh"]
