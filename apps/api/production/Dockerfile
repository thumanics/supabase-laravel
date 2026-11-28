# Versions
# https://hub.docker.com/r/serversideup/php/tags?name=8.4-fpm-nginx-alpine
# **CORRECTION/UPDATE:** The ARG should be set before the first FROM command
# VERSION ÉPINGLÉE (2026-10-12) : l'étiquette flottante `8.3-fpm-nginx-alpine`
# est passée à la v5.0.0, qui exige les bundles s6 dans
# /etc/s6-overlay/user-bundles.d. Notre bundle `user`, déclaré dans s6-rc.d,
# n'y est plus accepté : rc.init échoue (« can't create
# /etc/s6-overlay/s6-rc.d/user/type: Permission denied ») et aucun service ne
# démarre. C'est ce qui a mis DevTender hors ligne le 2026-10-11/12. Ne passer
# à la v5 qu'après migration des bundles.
ARG SERVERSIDEUP_PHP_VERSION=8.3-fpm-nginx-alpine-v4.5.1

# Add user/group
ARG USER_ID=9999
ARG GROUP_ID=9999
# pg_dump doit avoir la même version majeure que le serveur PostgreSQL
# (18 sur 192.168.1.13) : pg_dump 17 refuse de sauvegarder un serveur 18.
ARG POSTGRES_VERSION=18

# =================================================================
# Stage 1: Composer dependencies (builder)
# =================================================================
FROM serversideup/php:${SERVERSIDEUP_PHP_VERSION} AS base

USER root

ARG USER_ID
ARG GROUP_ID

# **NOTE:** Assuming docker-php-serversideup-set-id is available in the base image.
RUN docker-php-serversideup-set-id www-data $USER_ID:$GROUP_ID && \
    docker-php-serversideup-set-file-permissions --owner $USER_ID:$GROUP_ID --service nginx

WORKDIR /var/www/html
COPY --chown=www-data:www-data composer.json composer.lock ./
# Monorepo packages (composer path repository ../../packages/* = /var/packages),
# passed as an extra build context: --build-context packages=packages
COPY --from=packages --chown=www-data:www-data . /var/packages/
# Ensure we use the correct user for running composer
USER www-data
# COMPOSER_MIRROR_PATH_REPOS: copy the packages into vendor/ instead of
# symlinking them, so the final stage only needs vendor/.
RUN --mount=type=cache,target=/tmp/cache \
    COMPOSER_MIRROR_PATH_REPOS=1 COMPOSER_CACHE_DIR=/tmp/cache composer install \
    --no-dev \
    --no-interaction \
    --no-scripts \
    --optimize-autoloader \
    --no-progress \
    --ignore-platform-reqs \
    # Nettoyer le cache composer
    && rm -rf /var/www/.composer/cache
# **IMPROVEMENT:** Switching to www-data for composer install is safer.
# We will switch back to root in the next stage for system package installation.

# =================================================================
# Final Stage: Production image
# =================================================================
FROM serversideup/php:${SERVERSIDEUP_PHP_VERSION}

ARG USER_ID
ARG GROUP_ID
ARG TARGETPLATFORM
ARG POSTGRES_VERSION

WORKDIR /var/www/html

USER root

# Installer extensions PHP requises
RUN install-php-extensions \
    pdo_pgsql \
    pgsql \
    mbstring \
    xml \
    zip \
    bcmath \
    gd \
    redis \
    opcache \
    pcntl \
    sockets

RUN docker-php-serversideup-set-id www-data $USER_ID:$GROUP_ID && \
    docker-php-serversideup-set-file-permissions --owner $USER_ID:$GROUP_ID --service nginx

# Install system dependencies
# postgresql-client fournit pg_dump, requis par `backup:run` (spatie/laravel-backup,
# déclenché par SimpleBackupJob) : la base de production est PostgreSQL.
RUN --mount=type=cache,target=/var/cache/apk \
    apk upgrade && \
    apk add --no-cache \
    postgresql${POSTGRES_VERSION}-client \
    git \
    jq \
    lsof

# Configure shell aliases
# **IMPROVEMENT:** Using >> /etc/profile.d/aliases.sh is cleaner for Alpine/Linux setups
RUN echo "alias ll='ls -al'" > /etc/profile.d/aliases.sh && \
    echo "alias a='php artisan'" >> /etc/profile.d/aliases.sh && \
    echo "alias logs='tail -f storage/logs/laravel.log'" >> /etc/profile.d/aliases.sh && \
    chmod +x /etc/profile.d/aliases.sh

    # Configure PHP
COPY production/etc/php/conf.d/zzz-custom-php.ini /usr/local/etc/php/conf.d/zzz-custom-php.ini
ENV PHP_OPCACHE_ENABLE=1

# Production defaults of the image (each one can be overridden by the
# environment of the container). Measured on the pre-production (1 CPU): the
# application ships about 18 000 PHP files while the base image caches 10 000,
# so every request recompiled part of the framework; the files of an image never
# change, so their timestamps need no check; and PHP-FPM "ondemand" forked up to
# 20 workers fighting over the CPU. A static pool sized to the CPUs, set by
# PHP_FPM_PM_MAX_CHILDREN (about 2 to 4 per CPU), answers faster under load.
ENV PHP_OPCACHE_MAX_ACCELERATED_FILES=32531 \
    PHP_OPCACHE_MEMORY_CONSUMPTION=256 \
    PHP_OPCACHE_INTERNED_STRINGS_BUFFER=32 \
    PHP_OPCACHE_VALIDATE_TIMESTAMPS=0 \
    PHP_OPCACHE_REVALIDATE_FREQ=0 \
    PHP_OPCACHE_JIT=tracing \
    PHP_OPCACHE_JIT_BUFFER_SIZE=64M \
    PHP_FPM_PM_CONTROL=static \
    PHP_FPM_PM_MAX_CHILDREN=4 \
    PHP_FPM_PM_MAX_REQUESTS=1000

# A one-shot of s6 that fails (db-migration: a failed migration, or
# migrations still pending after the wait of scripts/db-migrate.sh) stops the
# container instead of leaving it up without its services. The base image
# sets the same value today; it is written here because the start-up relies
# on it. No time limit on the one-shots (0): db-migrate.sh bounds its own
# wait, and a long migration must not be cut by s6.
ENV S6_BEHAVIOUR_IF_STAGE2_FAILS=2
ENV S6_CMD_WAIT_FOR_SERVICES_MAXTIME=0

# Copy Composer dependencies from Stage 1
COPY --from=base --chown=www-data:www-data /var/www/html/vendor ./vendor
# The monorepo packages are autoloaded from ../../packages (composer.json
# psr-4 and path repository), i.e. /var/packages: without them every request
# and every artisan command fails on a missing service provider.
COPY --from=packages --chown=www-data:www-data . /var/packages/

# Copy application source code
COPY --chown=www-data:www-data composer.json composer.lock ./
COPY --chown=www-data:www-data app ./app
COPY --chown=www-data:www-data bootstrap ./bootstrap
COPY --chown=www-data:www-data config ./config
COPY --chown=www-data:www-data database ./database
COPY --chown=www-data:www-data public ./public
COPY --chown=www-data:www-data routes ./routes
COPY --chown=www-data:www-data storage ./storage
COPY --chown=www-data:www-data resources/ ./resources/
# Traductions fr/en/pt (auth, validation, mots de passe) : sans ce dossier,
# l'API renvoie les messages bruts ou en anglais en production.
COPY --chown=www-data:www-data lang ./lang
COPY --chown=www-data:www-data artisan artisan
# Horizon serves its dashboard assets from vendor/laravel/horizon/dist
# (since 5.x there is nothing to publish under public/vendor/horizon).


# ... (Après la ligne 'COPY --chown=www-data:www-data artisan artisan')

# =================================================================
# Correction: Nettoyage du cache de build avant le démarrage (Nouveau)
# =================================================================
# Si le build a laissé des fichiers de cache de l'étape Composer (rare, mais pour sécurité)
# ou si l'image de base a des optimisations. 
# On supprime TOUS les caches de configuration/routes/vues/composer.
USER root
RUN rm -f bootstrap/cache/*.php

# Pour les vues, on s'assure qu'elles ne sont pas compilées à l'avance.
# Laravel utilise storage/framework/views pour les vues compilées.
RUN rm -rf storage/framework/views/*

# Réinitialiser les permissions après le nettoyage
RUN docker-php-serversideup-set-file-permissions --owner $USER_ID:$GROUP_ID --service nginx

# =================================================================
# Suite de l'entrée : Configuration Nginx et S6
# =================================================================

# Configure Nginx and S6 overlay
COPY production/etc/nginx/conf.d/custom.conf /etc/nginx/conf.d/custom.conf
COPY production/etc/nginx/site-opts.d/http.conf /etc/nginx/site-opts.d/http.conf
COPY --chmod=755 production/etc/s6-overlay/ /etc/s6-overlay/

RUN mkdir -p /etc/nginx/conf.d && \
    chown -R www-data:www-data /etc/nginx && \
    chmod -R 755 /etc/nginx

# Switch to non-root user
USER www-data
