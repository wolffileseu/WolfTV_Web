# WolfTV Panel: PHP + Apache, with the tick cron in the same container.
# Build context: the repository root (see the WolfTV package's docker-compose.yml).
FROM php:8.3-apache

RUN apt-get update \
 && apt-get install -y --no-install-recommends libzip-dev unzip \
 && docker-php-ext-install pdo_mysql zip \
 && rm -rf /var/lib/apt/lists/* \
 && a2enmod rewrite headers \
 && printf 'upload_max_filesize = 512M\npost_max_size = 520M\nmemory_limit = 512M\nmax_execution_time = 600\n' > /usr/local/etc/php/conf.d/wolftv.ini \
 && printf '<Directory /var/www/html>\n  AllowOverride All\n</Directory>\nServerTokens Prod\nServerSignature Off\n' > /etc/apache2/conf-enabled/wolftv.conf

# the panel code; copied into the webroot volume on the first start, then the
# panel updates itself (System -> Install panel)
COPY . /usr/src/wolftv-panel
RUN rm -rf /usr/src/wolftv-panel/docker && chown -R www-data:www-data /usr/src/wolftv-panel

COPY docker/entrypoint.sh /usr/local/bin/wolftv-panel-entrypoint
RUN chmod 0755 /usr/local/bin/wolftv-panel-entrypoint

VOLUME ["/var/www/html"]
ENTRYPOINT ["/usr/local/bin/wolftv-panel-entrypoint"]
CMD ["apache2-foreground"]
