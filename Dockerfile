FROM php:8.3-cli-bookworm AS base

RUN apt-get update \
    && apt-get install -y --no-install-recommends unzip libzip-dev sqlite3 ca-certificates curl \
    && docker-php-ext-install zip \
    && rm -rf /var/lib/apt/lists/*

ARG DUCKDB_VERSION=1.4.2
RUN curl -fsSL "https://github.com/duckdb/duckdb/releases/download/v${DUCKDB_VERSION}/duckdb_cli-linux-amd64.zip" -o /tmp/duckdb.zip \
    && unzip /tmp/duckdb.zip -d /usr/local/bin \
    && chmod +x /usr/local/bin/duckdb \
    && rm /tmp/duckdb.zip

WORKDIR /app
ENV DATA_DIR=/var/lib/air_quality \
    DUCKDB_BIN=/usr/local/bin/duckdb \
    APP_PORT=8080

# Test image: the app plus PHPUnit. Run with `docker compose run --rm test`.
FROM base AS test
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY composer.json composer.lock /app/
RUN composer install --no-interaction --no-progress --prefer-dist
COPY . /app
CMD ["vendor/bin/phpunit"]

# Runtime image (default target): no Composer, no dev dependencies.
FROM base AS app
COPY . /app
# Strip CRLF line endings in case the repo was checked out on Windows without .gitattributes applied.
RUN sed -i 's/\r$//' /app/docker/entrypoint.sh && chmod +x /app/docker/entrypoint.sh

VOLUME ["/var/lib/air_quality"]
EXPOSE 8080

ENTRYPOINT ["/app/docker/entrypoint.sh"]
