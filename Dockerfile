# Use the official PHP image with Apache
# Project requires PHP 8.2+ (AGENTS.md); 7.4 was too old for current code.
FROM php:8.2-apache
EXPOSE 80
# Install necessary PHP extensions
RUN apt-get update && apt-get install -y \
    libfreetype6-dev \
    libjpeg62-turbo-dev \
    libpng-dev \
    zlib1g-dev \
    libzip-dev \
    zip \
    unzip \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j$(nproc) gd \
    && docker-php-ext-install pdo pdo_mysql \
    && docker-php-ext-install zip \
    && docker-php-ext-install opcache
# Recommended production OPcache settings (see docs/php-opcache-production.ini)
COPY docs/php-opcache-production.ini /usr/local/etc/php/conf.d/opcache.ini

# copy contents into directory
COPY . /var/www/html

# Set appropriate permissions
RUN chown -R www-data:www-data /var/www/html
RUN chmod -R 755 /var/www/html

# Set working directory
WORKDIR /var/www/html