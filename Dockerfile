# Eagle – one small container: nginx + PHP-FPM (ondemand) on Alpine. ~10-15MB RAM when idle.
# Settings come from environment variables (set in Dokploy): EAGLE_DB_HOST, EAGLE_DB_PORT,
# EAGLE_DB_NAME, EAGLE_DB_USER, EAGLE_DB_PASS. Tables are created/updated on start (docker/migrate.php).
FROM alpine:3.20

RUN apk add --no-cache nginx php83 php83-fpm php83-pdo php83-pdo_mysql php83-mbstring php83-opcache php83-openssl \
 && rm -f /etc/nginx/http.d/default.conf /etc/php83/php-fpm.d/www.conf

COPY docker/nginx.conf   /etc/nginx/http.d/eagle.conf
COPY docker/php-fpm.conf /etc/php83/php-fpm.d/eagle.conf
COPY docker/php.ini      /etc/php83/conf.d/90-eagle.ini
COPY docker/start.sh docker/migrate.php /app/
COPY mysql/ /app/mysql/
# only these two files are reachable from the browser
COPY index.html api.php /app/public/

RUN chmod +x /app/start.sh && mkdir -p /run/nginx
EXPOSE 80
CMD ["/app/start.sh"]
