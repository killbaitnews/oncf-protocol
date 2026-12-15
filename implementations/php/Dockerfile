FROM php:8.6-apache AS runtime
RUN apt-get update \
    && apt-get install -y --no-install-recommends libcurl4-openssl-dev libicu-dev libonig-dev libsqlite3-dev \
    && for extension in curl intl mbstring pdo_sqlite; do \
        php -r "exit(extension_loaded('$extension') ? 0 : 1);" \
        || docker-php-ext-install -j"$(nproc)" "$extension"; \
    done \
    && rm -rf /var/lib/apt/lists/*
WORKDIR /app/implementations/php
COPY implementations/php/bootstrap.php implementations/php/composer.json ./
COPY implementations/php/src ./src
COPY implementations/php/public ./public
COPY implementations/php/bin ./bin
COPY implementations/php/tests ./tests
COPY TEST_VECTORS.json FEDERATION_SCENARIOS.json /app/
COPY implementations/php/deploy/apache.conf /etc/apache2/sites-available/000-default.conf
COPY implementations/php/deploy/php.ini /usr/local/etc/php/conf.d/oncf.ini
RUN printf 'Listen 8080\n' > /etc/apache2/ports.conf \
    && sed -i '/^Listen 8080$/d' /etc/apache2/sites-available/000-default.conf \
    && php bin/oncf lint \
    && php tests/run.php \
    && mkdir -p /var/lib/oncf \
    && chown www-data:www-data /var/lib/oncf
ENV ONCF_DATABASE=/var/lib/oncf/oncf.sqlite
VOLUME ["/var/lib/oncf"]
EXPOSE 8080
