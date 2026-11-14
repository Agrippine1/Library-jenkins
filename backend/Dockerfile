FROM php:8.2-apache

RUN docker-php-ext-install pdo pdo_mysql \
    && a2enmod rewrite \
    && apachectl -M 2>&1 | grep -q rewrite_module \
    && echo "Apache rewrite module enabled successfully"

RUN echo "ServerName localhost" >> /etc/apache2/apache2.conf

WORKDIR /var/www/html

COPY public/ ./
COPY src/ ./src/

EXPOSE 80
