# mysqldump for remote backups of a MySQL database. Debian only ships MariaDB's
# client, which refuses the self-signed certificate of a MySQL 8.4 server; this one is
# the client of that MySQL release, taken from its official image for the same platform.
FROM mysql:8.4 AS mysql-client

# Apache with mod_php, not because it is fashionable but because it is the same
# shape as the shared hosting this has to run on. One image, one process.
FROM php:8.5-apache

# Passed by CI from the git tag, so the running app knows its own version.
ARG VERSION=0.5.6
ENV PHAROS_VERSION=${VERSION}

# unzip is not in the base image, and without it composer cannot unpack a single
# package from dist. OPcache is part of PHP itself since 8.5; the ini below tunes it.
# GD with JPEG and WebP: Dompdf needs it to draw a PNG or WebP logo on the
# monthly report PDF. PHP's own upload limits (2 MB a file) were below the 4 MB
# the Cachet import promises; these take every upload the app states, with room.
# The image has no php.ini, so PHP printed its warning about a form over the limit
# before any header: the 413 went out as a 200 with that warning on top. Logged now.
# Debian leaves it to the host whether www-data may ping, and Docker inside an LXC
# container or without root says no. With this capability on the program it works with
# Docker's own defaults. Only "permitted": with "effective" the program would not even
# start where NET_RAW is dropped, while the sysctl in compose.yaml can still allow it.
RUN apt-get update \
 && apt-get install -y --no-install-recommends unzip iputils-ping libcap2-bin libzip-dev libpng-dev libjpeg62-turbo-dev libwebp-dev \
 && rm -rf /var/lib/apt/lists/* \
 && setcap cap_net_raw+p "$(command -v ping)" \
 && a2enmod rewrite headers \
 && docker-php-ext-configure gd --with-jpeg --with-webp \
 && docker-php-ext-install -j"$(nproc)" pdo_mysql bcmath zip gd \
 && printf 'opcache.enable=1\nopcache.validate_timestamps=0\nopcache.memory_consumption=128\n' \
    > /usr/local/etc/php/conf.d/opcache.ini \
 && printf 'expose_php=Off\n' > /usr/local/etc/php/conf.d/hardening.ini \
 && printf 'upload_max_filesize=8M\npost_max_size=16M\ndisplay_errors=Off\n' > /usr/local/etc/php/conf.d/uploads.ini

ENV APACHE_DOCUMENT_ROOT=/var/www/html/public
RUN sed -ri 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' \
      /etc/apache2/sites-available/*.conf /etc/apache2/apache2.conf

# No version banner and no dotfiles; public/.htaccess adds nosniff and a
# sandbox for uploads that Apache serves itself (mod_headers, enabled above).
COPY docker/apache-hardening.conf /etc/apache2/conf-available/zz-pharos-hardening.conf
RUN a2enconf zz-pharos-hardening

COPY --from=mysql-client /usr/bin/mysqldump /usr/local/bin/mysqldump
COPY --from=mysql-client /usr/share/doc/mysql-community-server-minimal/LICENSE /usr/share/doc/mysqldump/LICENSE

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
WORKDIR /var/www/html

# Dependencies first so a code change does not re-resolve the whole tree.
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction

COPY . .
# The version travels with the code, as in the release zip: stamp the config so
# the Updates screen shows the tag even when the environment is not passed on.
# database/data takes the SQLite volume. The copy in /opt/pharos is what the
# entrypoint puts back when an older compose.yaml mounts a volume over database/.
RUN sed -i "s/'version' => env('PHAROS_VERSION', '[^']*')/'version' => env('PHAROS_VERSION', '${VERSION}')/" config/pharos.php \
 && grep -q "'${VERSION}'" config/pharos.php \
 && composer dump-autoload --optimize --no-interaction \
 && mkdir -p database/data /opt/pharos/database \
 && cp -R database/migrations database/seeders database/factories /opt/pharos/database/ \
 && chown -R www-data:www-data storage bootstrap/cache database

COPY docker/entrypoint.sh /usr/local/bin/entrypoint
COPY docker/healthcheck.sh /usr/local/bin/pharos-healthcheck
# Not run here: the updater service of compose.yaml reads it out of this image and runs it.
COPY docker/updater.sh /usr/local/bin/pharos-updater
RUN chmod +x /usr/local/bin/entrypoint /usr/local/bin/pharos-healthcheck /usr/local/bin/pharos-updater

EXPOSE 80
# /up for the app; for the scheduler container, the time of its last check run.
HEALTHCHECK --interval=30s --timeout=5s --start-period=20s --retries=3 \
  CMD ["pharos-healthcheck"]
ENTRYPOINT ["entrypoint"]
CMD ["apache2-foreground"]
