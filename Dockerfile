FROM php:8.4-cli AS composer-stage
WORKDIR /app
RUN apt-get update && apt-get install -y --no-install-recommends unzip git \
    && rm -rf /var/lib/apt/lists/*
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY . .
RUN composer install \
    --no-dev \
    --no-interaction \
    --prefer-dist \
    --optimize-autoloader \
    --no-scripts

FROM node:22-bookworm-slim AS assets-stage
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY vite.config.js ./
COPY resources ./resources
COPY public ./public
COPY --from=composer-stage /app/vendor/tightenco/ziggy ./vendor/tightenco/ziggy
RUN npm run build

FROM php:8.4-fpm
WORKDIR /var/www/html

RUN apt-get update && apt-get install -y --no-install-recommends \
    nginx \
    libsqlite3-dev \
    libicu-dev \
    libzip-dev \
    sqlite3 \
    unzip \
    && docker-php-ext-install -j"$(nproc)" pdo_sqlite intl bcmath zip opcache \
    && rm -rf /var/lib/apt/lists/* \
    && rm -f /etc/nginx/sites-enabled/default /etc/nginx/conf.d/default.conf \
    && mkdir -p /etc/nginx/templates /var/log/nginx \
    && ln -sf /dev/stdout /var/log/nginx/access.log \
    && ln -sf /dev/stderr /var/log/nginx/error.log

RUN printf 'upload_max_filesize=64M\npost_max_size=64M\nmemory_limit=256M\nmax_execution_time=60\nopcache.enable=1\nopcache.validate_timestamps=0\n' > /usr/local/etc/php/conf.d/rootstock.ini

COPY . .
COPY --from=composer-stage /app/vendor ./vendor
COPY --from=assets-stage /app/public/build ./public/build

RUN cp docker/php-fpm.conf /usr/local/etc/php-fpm.d/zz-rootstock.conf \
    && cp docker/nginx.conf /etc/nginx/templates/default.conf.template \
    && sed -i 's/\r$//' /usr/local/etc/php-fpm.d/zz-rootstock.conf /etc/nginx/templates/default.conf.template \
    && mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs bootstrap/cache \
    && php artisan package:discover --ansi \
    && cp docker/start.sh /usr/local/bin/start.sh \
    && sed -i 's/\r$//' /usr/local/bin/start.sh \
    && chmod +x /usr/local/bin/start.sh

EXPOSE 8080
ENTRYPOINT ["/usr/local/bin/start.sh"]
