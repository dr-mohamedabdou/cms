# Development image only. Production targets plain shared hosting (docs/INSTALLATION.md).
FROM php:8.3-apache

RUN apt-get update \
    && apt-get install -y --no-install-recommends libicu-dev libzip-dev libpng-dev libjpeg62-turbo-dev libwebp-dev libfreetype6-dev unzip git \
    && docker-php-ext-configure gd --with-jpeg --with-webp --with-freetype \
    && docker-php-ext-install intl pdo_mysql zip gd \
    && a2enmod rewrite headers \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# The project is bind-mounted and owned by the host user; without this, git
# refuses it ("dubious ownership") and the release tooling cannot list files.
RUN git config --system --add safe.directory /var/www/cms

# Serve only public/ (ADR-017: code and config stay outside the web root).
ENV APACHE_DOCUMENT_ROOT=/var/www/cms/public
RUN sed -ri 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf \
    && sed -ri 's!AllowOverride None!AllowOverride All!g' /etc/apache2/apache2.conf

WORKDIR /var/www/cms
