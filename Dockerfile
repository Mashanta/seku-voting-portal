
FROM php:8.2-cli

# Install system libraries and tools
RUN apt-get update && apt-get install -y --no-install-recommends \
    libsqlite3-dev \
    libzip-dev \
    pkg-config \
    unzip \
    git \
    && rm -rf /var/lib/apt/lists/*

# Install PHP extensions
RUN docker-php-ext-install pdo_sqlite zip

WORKDIR /app

# Install Composer
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

COPY composer.json composer.lock ./

RUN composer install --no-dev --prefer-dist --no-interaction --no-progress

COPY . .

EXPOSE 8080

CMD ["sh", "-c", "php -d upload_max_filesize=25M -d post_max_size=27M -S 0.0.0.0:${PORT:-8080} -t ."]
