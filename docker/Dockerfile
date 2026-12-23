# PHPNuxBill web server (Apache + PHP). The code is not copied in: it is mounted at /var/www/html (see compose.yml),
# so the in-app updater, the Marketplace and the files PHPNuxBill writes while it runs are kept across rebuilds.
FROM php:8.3-apache

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        libfreetype6-dev libjpeg62-turbo-dev libpng-dev libzip-dev \
        freeradius-utils mariadb-client unzip \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j"$(nproc)" gd pdo_mysql mysqli zip \
    && a2enmod rewrite headers remoteip \
    && rm -rf /var/lib/apt/lists/*

COPY apache.conf /etc/apache2/conf-enabled/phpnuxbill.conf
COPY php.ini /usr/local/etc/php/conf.d/phpnuxbill.ini
COPY forwarded.php /usr/local/etc/php/forwarded.php
COPY entrypoint.sh cron.sh /usr/local/bin/
RUN chmod +x /usr/local/bin/entrypoint.sh /usr/local/bin/cron.sh

ENTRYPOINT ["entrypoint.sh"]
CMD ["apache2-foreground"]
