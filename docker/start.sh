#!/bin/sh
# Eagle container start: update the database tables, then run PHP-FPM and nginx.
set -e
php83 /app/migrate.php
php-fpm83 -D
exec nginx -g 'daemon off;'
