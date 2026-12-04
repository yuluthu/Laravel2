# syntax=docker/dockerfile:1

# One image runs every role: the web app by default, Reverb or migrations by
# overriding the command (see docker/compose.production.yaml).

ARG PHP_IMAGE=dunglas/frankenphp:1-php8.4

# --- Front-end assets. The Vite build calls `php artisan` (Wayfinder route
# generation), so this stage has PHP, all Composer packages and Node.
FROM ${PHP_IMAGE} AS assets

RUN install-php-extensions intl zip
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY --from=node:22-bookworm-slim /usr/local/bin/node /usr/local/bin/node
COPY --from=node:22-bookworm-slim /usr/local/lib/node_modules /usr/local/lib/node_modules
RUN ln -s ../lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm

WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-interaction --no-scripts --no-autoloader --prefer-dist
COPY package.json package-lock.json ./
RUN npm ci
COPY . .
RUN composer dump-autoload

# Baked into the JavaScript bundle, so they are set at build time, not run time.
ARG VITE_APP_NAME
ARG VITE_REVERB_APP_KEY
ARG VITE_REVERB_HOST
ARG VITE_REVERB_PORT=443
ARG VITE_REVERB_SCHEME=https
RUN npm run build

# --- Runtime: production Composer packages and the built assets only.
FROM ${PHP_IMAGE} AS app

RUN install-php-extensions pdo_mysql pcntl intl zip opcache
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-scripts --no-autoloader --prefer-dist
COPY . .
COPY --from=assets /app/public/build public/build

RUN composer dump-autoload --optimize --no-dev \
    && php artisan storage:link \
    && chmod +x docker/entrypoint.sh \
    && useradd --create-home --uid 1000 app \
    && chown -R app:app storage bootstrap/cache /data /config

USER app
ENV LOG_CHANNEL=stderr

# 8000: web, 8080: Reverb.
EXPOSE 8000 8080
ENTRYPOINT ["/app/docker/entrypoint.sh"]
CMD ["frankenphp", "php-server", "--root", "public/", "--listen", ":8000"]
