FROM php:8.1-fpm

# Instalar dependencias del sistema
RUN apt-get update && apt-get install -y \
    git \
    unzip \
    libzip-dev \
    librabbitmq-dev \
    libssl-dev \
    && docker-php-ext-install zip pdo pdo_mysql sockets \
    && pecl install amqp \
    && docker-php-ext-enable amqp \
    && apt-get clean && rm -rf /var/lib/apt/lists/*

# Instalar Composer
COPY --from=composer:latest /usr/bin/composer /usr/bin/composer

# Configurar usuario para evitar problemas de permisos
RUN usermod -u 1000 www-data && groupmod -g 1000 www-data

# Crear directorio de cache de Composer con permisos correctos
RUN mkdir -p /var/www/.composer && chown -R www-data:www-data /var/www/.composer

# Establecer directorio de trabajo
WORKDIR /var/www/symfony

USER www-data
