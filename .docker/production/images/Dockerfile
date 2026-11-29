# syntax=docker/dockerfile:1.29

FROM php:8.6-fpm-alpine AS base

ENV BUN_INSTALL=/usr/local/bun
ENV PATH="${BUN_INSTALL}/bin:${PATH}"

# The PHP image is rebuilt when PHP or Alpine releases, not when an Alpine
# package gets a security fix, such as libcurl's. Take those at every build.
RUN apk upgrade --no-cache

RUN apk add --no-cache \
    bash \
    curl \
    git \
    icu-dev \
    libzip-dev \
    nginx \
    oniguruma-dev \
    sqlite \
    su-exec \
    unzip

RUN curl -fsSL https://bun.sh/install | bash -s bun-v1.4.5 \
    && ln -sf "${BUN_INSTALL}/bin/bun" /usr/local/bin/bun

ADD --chmod=0755 https://github.com/mlocati/docker-php-extension-installer/releases/download/2.13.4/install-php-extensions /usr/local/bin/

# PHP 8.6 images no longer bundle mbstring, so it is listed here.
RUN install-php-extensions pdo_sqlite sqlite3 zip exif pcntl intl opcache bcmath mbstring @composer

# Sentry's profiler. Excimer 1.2.7, the newest on PECL, does not build on
# PHP 8.6; the fix is on master but not released. Build that commit until a
# release has it, then go back to `install-php-extensions excimer` above.
ARG EXCIMER_COMMIT=51fb329e9595c1b4fd5a7823f44076be73fa2113
RUN apk add --no-cache --virtual .excimer-build $PHPIZE_DEPS \
    && mkdir /tmp/excimer \
    && curl -fsSL "https://codeload.github.com/wikimedia/mediawiki-php-excimer/tar.gz/${EXCIMER_COMMIT}" \
        | tar -xz --strip-components=1 -C /tmp/excimer \
    && cd /tmp/excimer \
    && phpize \
    && ./configure \
    && make -j"$(nproc)" \
    && make install \
    && docker-php-ext-enable excimer \
    && cd / \
    && rm -rf /tmp/excimer \
    && apk del .excimer-build

WORKDIR /var/www/html

FROM base AS php-build

ENV APP_ENV=production
ENV APP_DEBUG=false
ENV APP_URL=https://traceway.online
ENV CACHE_STORE=file
ENV DB_CONNECTION=sqlite
ENV DB_DATABASE=/tmp/traceway-build.sqlite
ENV QUEUE_CONNECTION=sync
ENV SESSION_DRIVER=file

COPY apps/app/ /var/www/html/

RUN APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA= \
    cp .env.production .env \
    && mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs bootstrap/cache \
    && touch /tmp/traceway-build.sqlite \
    && composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader \
    && bun install --frozen-lockfile \
    && bun run build:ssr \
    && rm -f .env public/hot

FROM node:26-alpine AS web-build

WORKDIR /src

COPY apps/web/package.json apps/web/package-lock.json ./
RUN npm ci

COPY apps/web/ ./

ENV PUBLIC_SITE_URL=https://traceway.online

RUN npm run build

# Storybook, served at /storybook/app/ and /storybook/web/. The planner's runs
# on Node and imports the routes Wayfinder wrote during build:ssr; its Garmin
# stories show the store screens and the watch's drawables.
FROM php-build AS storybook-app-build

RUN apk add --no-cache nodejs

COPY apps/garmin/store /var/www/garmin/store
COPY apps/garmin/resources/drawables /var/www/garmin/resources/drawables

RUN bun run build-storybook

FROM web-build AS storybook-web-build

RUN npm run build-storybook

FROM node:26-alpine AS mail-build

WORKDIR /src/apps/mail

COPY apps/mail/package.json apps/mail/package-lock.json ./
RUN npm ci

COPY apps/mail/ ./

RUN npm run build

FROM base AS runtime

# Node runs the server-side renderer. bun cannot parse React's production
# server build, and the bundle carries everything else it needs.
RUN apk add --no-cache nodejs

COPY apps/app/ /var/www/html/
COPY --from=php-build /var/www/html/vendor /var/www/html/vendor
COPY --from=php-build /var/www/html/public/build /var/www/html/public/build
COPY --from=php-build /var/www/html/bootstrap/ssr /var/www/html/bootstrap/ssr
COPY --from=mail-build /src/apps/app/resources/views/mail/compiled /var/www/html/resources/views/mail/compiled
COPY --from=web-build /src/dist /var/www/web
COPY --from=storybook-app-build /var/www/html/storybook-static /var/www/storybook/app
COPY --from=storybook-web-build /src/storybook-static /var/www/storybook/web

RUN rm -f public/hot

RUN --mount=type=secret,id=runtime_env,target=/run/secrets/runtime_env \
    install -m 0644 /run/secrets/runtime_env /var/www/html/.env.production \
    && cp /var/www/html/.env.production /var/www/html/.env \
    && chown www-data:www-data /var/www/html/.env /var/www/html/.env.production \
    && chmod 0640 /var/www/html/.env /var/www/html/.env.production

COPY .docker/production/images/configs/nginx/nginx.conf /etc/nginx/nginx.conf
COPY .docker/production/images/configs/nginx/security-headers.conf /etc/nginx/security-headers.conf
COPY .docker/production/images/configs/nginx/storybook-headers.conf /etc/nginx/storybook-headers.conf
COPY --from=web-build /src/nginx-csp.conf /etc/nginx/nginx-csp.conf
COPY .docker/production/images/configs/php/app.ini /usr/local/etc/php/conf.d/zz-app.ini
COPY .docker/production/images/configs/php/opcache.ini /usr/local/etc/php/conf.d/zz-opcache.ini
COPY .docker/production/images/configs/php-fpm/zz-traceway.conf /usr/local/etc/php-fpm.d/zz-traceway.conf
COPY .docker/production/images/configs/app/entrypoint.sh /usr/local/bin/traceway-entrypoint
COPY .docker/production/images/configs/app/post-deploy.sh /usr/local/bin/traceway-post-deploy

# The build writes bootstrap/ssr for its owner only; the renderer runs as
# www-data.
RUN chmod +x /usr/local/bin/traceway-entrypoint /usr/local/bin/traceway-post-deploy \
    && chmod -R a+rX /var/www/html/bootstrap/ssr \
    && install -d -m 0775 \
      /run/nginx \
      /var/lib/nginx/tmp/client_body \
      /var/www/html/bootstrap/cache \
      /var/www/html/storage/app/public \
      /var/www/html/storage/database \
      /var/www/html/storage/framework/cache/data \
      /var/www/html/storage/framework/sessions \
      /var/www/html/storage/framework/testing \
      /var/www/html/storage/framework/views \
      /var/www/html/storage/logs \
    && ln -sfn /var/www/html/storage/app/public /var/www/html/public/storage

# nginx will not start on a config it cannot read, such as a missing or
# misnamed hash file from the content site's build. The build fails here
# instead of the deploy.
RUN nginx -t

EXPOSE 8080

ENTRYPOINT ["/usr/local/bin/traceway-entrypoint"]
