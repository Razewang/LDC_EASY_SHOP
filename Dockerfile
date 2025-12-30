FROM php:8.3-fpm-alpine

WORKDIR /var/www/html

RUN apk add --no-cache \
    nginx \
    curl \
    bash \
    && docker-php-ext-install pdo pdo_sqlite mbstring

COPY . /var/www/html/

COPY docker/nginx.conf /etc/nginx/nginx.conf
COPY docker/default.conf /etc/nginx/http.d/default.conf

RUN mkdir -p /var/www/html/data /var/www/html/logs /run/nginx /var/log/nginx \
    && chown -R www-data:www-data /var/www/html/data /var/www/html/logs \
    && chmod -R 775 /var/www/html/data /var/www/html/logs

COPY docker/entrypoint.sh /entrypoint.sh
RUN chmod +x /entrypoint.sh

EXPOSE 80

HEALTHCHECK --interval=30s --timeout=3s --start-period=5s --retries=3 \
    CMD curl -f http://localhost/ || exit 1

ENTRYPOINT ["/entrypoint.sh"]

