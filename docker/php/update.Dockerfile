FROM php:8.3.37-apache-trixie

ENV DEBIAN_FRONTEND=noninteractive \
    APACHE_RUN_USER=bitrix \
    APACHE_RUN_GROUP=bitrix \
    PHP_IDE_CONFIG="serverName=app-dev"

# apt: IPv4, таймауты, сохранение .deb для кеша BuildKit
RUN rm -f /etc/apt/apt.conf.d/docker-clean \
    && printf 'Acquire::ForceIPv4 "true";\nAcquire::Retries "3";\nAcquire::http::Timeout "20";\nBinary::apt::APT::Keep-Downloaded-Packages "true";\n' \
       > /etc/apt/apt.conf.d/99custom
    # Опционально: ближайшее зеркало, если deb.debian.org медленный
    # && sed -i 's|deb.debian.org|mirror.nl.leaseweb.net|g' /etc/apt/sources.list.d/debian.sources

# Системные пакеты (кеш пакетов живёт между сборками)
RUN --mount=type=cache,target=/var/cache/apt,sharing=locked \
    --mount=type=cache,target=/var/lib/apt,sharing=locked \
    apt-get update \
    && apt-get install -y --no-install-recommends \
        nginx \
        dos2unix \
        unzip \
        git \
        supervisor \
        libicu-dev \
        libzip-dev \
        libpng-dev \
        libjpeg-dev \
        libfreetype6-dev \
        libxml2-dev \
        libreoffice-writer \
        libreoffice-calc \
        fonts-dejavu \
        fonts-liberation

# PHP-расширения для Bitrix
RUN docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j"$(nproc)" \
        gd intl mysqli pdo_mysql zip soap opcache

# Xdebug. Версия 3.1.6 из dev.Dockerfile не поддерживает PHP 8.3, поэтому 3.3.x
RUN pecl install xdebug-3.3.2 \
    && docker-php-ext-enable xdebug

# Модули Apache + пользователь bitrix
RUN a2enmod \
    rewrite \
    headers \
    expires \
    proxy \
    proxy_http \
    proxy_wstunnel \
    proxy_balancer \
    lbmethod_byrequests \
    && groupadd --system bitrix \
    && useradd --system --gid bitrix --create-home --shell /bin/bash bitrix

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

# Конфиги и скрипты (меняются редко, поэтому выше COPY всего кода)
COPY ./init/php/custom-php.ini /usr/local/etc/php/conf.d/custom-php.ini
COPY ./init/php/xdebug.ini /usr/local/etc/php/conf.d/docker-php-ext-xdebug.ini
COPY ./init/apache/ports.conf /etc/apache2/ports.conf
COPY ./init/nginx/conf /etc/nginx/
COPY ./init/php/app-entrypoint.sh /usr/local/bin/app-entrypoint.sh
COPY ./init/nginx/nginx-entrypoint.sh /usr/local/bin/nginx-entrypoint.sh
COPY ./init/apache/push-proxy.conf /etc/apache2/conf-available/push-proxy.conf

# Ядро Bitrix из прежнего образа (в репозитории его нет)
COPY --from=maximniistrom/bitrix:ic.23.300.101-custom_2 --chown=bitrix:bitrix /var/www/html/bitrix /var/www/html/bitrix

# Код проекта (ложится поверх ядра, как раньше в dev.Dockerfile)
COPY . /var/www/html

# Пока так, в дальнейшем избавимся от ./init
RUN rm -rf /var/www/html/init \
    && rm -rf /var/www/html/bitrix/cache/* /var/www/html/bitrix/managed_cache/* \
    && dos2unix /usr/local/bin/nginx-entrypoint.sh /usr/local/bin/app-entrypoint.sh \
    && chmod +x /usr/local/bin/nginx-entrypoint.sh /usr/local/bin/app-entrypoint.sh \
    && mkdir -p /var/run /var/cache/nginx \
    && chown -R bitrix:bitrix /etc/nginx /usr/local/bin/nginx-entrypoint.sh /usr/local/bin/app-entrypoint.sh /var/run /var/cache/nginx \
    && a2enconf push-proxy \
    && echo "===== DEBIAN VERSION =====" \
    && cat /etc/os-release \
    && echo "===== NGINX PACKAGE VERSION =====" \
    && dpkg-query -W -f='${binary:Package} ${Version}\n' 'nginx*'
WORKDIR /var/www/html