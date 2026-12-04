# WHMCS 9.1 test install: PHP 8.3 + Apache + ionCube Loader 15. See README.md.
# Bookworm, because PHP 8.3's imap extension needs libc-client, which later Debian dropped.
FROM php:8.3-apache-bookworm

RUN apt-get update && apt-get install -y --no-install-recommends \
      libc-client-dev libkrb5-dev libfreetype6-dev libjpeg62-turbo-dev libpng-dev \
      libicu-dev libgmp-dev libxml2-dev libzip-dev unzip curl ca-certificates \
 && docker-php-ext-configure gd --with-freetype --with-jpeg \
 && PHP_OPENSSL=yes docker-php-ext-configure imap --with-kerberos --with-imap-ssl \
 && docker-php-ext-install -j"$(nproc)" gd imap intl bcmath gmp soap zip pdo_mysql mysqli opcache \
 && a2enmod rewrite \
 && rm -rf /var/lib/apt/lists/*

# ionCube Loader: the current release for this CPU (x86-64 or aarch64). WHMCS 9.x needs 15.0.0 or higher;
# the build fails if the downloaded loader is older.
RUN set -eux; \
    case "$(uname -m)" in x86_64) arch=x86-64 ;; aarch64) arch=aarch64 ;; *) echo "unsupported arch"; exit 1 ;; esac; \
    curl -fsSL "https://downloads.ioncube.com/loader_downloads/ioncube_loaders_lin_${arch}.tar.gz" -o /tmp/ioncube.tgz; \
    tar -xzf /tmp/ioncube.tgz -C /tmp; \
    ext_dir="$(php -r 'echo ini_get("extension_dir");')"; \
    cp /tmp/ioncube/ioncube_loader_lin_8.3.so "$ext_dir/"; \
    echo "zend_extension=ioncube_loader_lin_8.3.so" > /usr/local/etc/php/conf.d/00-ioncube.ini; \
    rm -rf /tmp/ioncube /tmp/ioncube.tgz; \
    php -v | grep -Eq 'ionCube PHP Loader v(1[5-9]|[2-9][0-9])\.' || { php -v; echo "ionCube Loader 15+ required"; exit 1; }

COPY php/whmcs.ini /usr/local/etc/php/conf.d/whmcs.ini
