# Dev/test web server for Together in Council. Not used in production.
FROM php:8.3-apache

RUN apt-get update \
 && apt-get install -y --no-install-recommends libzip-dev libpng-dev unzip git \
 && docker-php-ext-install pdo_mysql zip gd \
 && a2enmod rewrite headers \
 && sed -ri 's/AllowOverride None/AllowOverride All/g' /etc/apache2/apache2.conf \
 && rm -rf /var/lib/apt/lists/*

# PHP's stock development php.ini (shows errors; output_buffering on like the
# distro php.ini on the live server).
RUN cp "$PHP_INI_DIR/php.ini-development" "$PHP_INI_DIR/php.ini"

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# Pass the BOARD_* variables from docker-compose through to PHP's getenv()
RUN printf 'PassEnv BOARD_DB_HOST BOARD_DB_NAME BOARD_DB_USER BOARD_DB_PASS BOARD_BASE_URL BOARD_PASSWORD_BREACH_CHECK BOARD_APP_ENV\n' \
      > /etc/apache2/conf-enabled/board-env.conf

WORKDIR /var/www/html
