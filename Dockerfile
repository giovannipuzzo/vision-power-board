FROM php:8.4-apache
RUN apt-get update && apt-get install -y --no-install-recommends libzip-dev libpq-dev \
    && pecl install mongodb-2.5.8 \
    && docker-php-ext-enable mongodb \
    && docker-php-ext-install pdo_mysql pdo_pgsql zip \
    && rm -rf /var/lib/apt/lists/*
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
RUN a2enmod rewrite headers && sed -i '/<Directory \/var\/www\/>/,/<\/Directory>/s/AllowOverride None/AllowOverride FileInfo/' /etc/apache2/apache2.conf
WORKDIR /var/www
COPY composer.json /var/www/composer.json
RUN composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader
COPY app/ /var/www/app/
COPY data/ /var/www/data/
COPY config/ /var/www/config/
COPY plugins/ /var/www/plugins/
COPY bin/ /var/www/bin/
COPY public/ /var/www/html/
