# PHP 8.4 + pilote MariaDB + pdftotext, pour lancer les imports depuis le PC
# (o2switch n'a pas pdftotext, le PHP local n'a pas pdo_mysql).
FROM php:8.4-cli
RUN apt-get update && apt-get install -y --no-install-recommends poppler-utils \
 && rm -rf /var/lib/apt/lists/* \
 && docker-php-ext-install pdo_mysql
