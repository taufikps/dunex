FROM php:8.2-apache

RUN apt-get update \
    && apt-get install -y --no-install-recommends libcurl4-openssl-dev \
    && docker-php-ext-install curl pdo_mysql \
    && a2enmod rewrite \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /var/www/html
COPY . .
COPY --chown=www-data:www-data config.example.php /var/www/html/config.php
RUN mkdir -p /var/www/html/upload \
    && chown www-data:www-data /var/www/html/upload

EXPOSE 80
