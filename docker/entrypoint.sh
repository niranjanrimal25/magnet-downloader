#!/bin/sh
set -e
cd /var/www/html

mkdir -p storage/app/downloads storage/app/aria2 storage/logs bootstrap/cache database
touch database/database.sqlite
chown -R www-data:www-data storage database 2>/dev/null || true

if [ ! -f .env ]; then
  cp .env.example .env
fi

# Important runtime values inside the container (override .env.example)
sed -i 's|^APP_URL=.*|APP_URL=http://localhost:8000|' .env || true
sed -i 's|^DB_CONNECTION=.*|DB_CONNECTION=sqlite|' .env || true
sed -i 's|^QUEUE_CONNECTION=.*|QUEUE_CONNECTION=database|' .env || true
sed -i 's|^CACHE_STORE=.*|CACHE_STORE=database|' .env || true
sed -i 's|^SESSION_DRIVER=.*|SESSION_DRIVER=database|' .env || true

if ! grep -q '^APP_KEY=base64:' .env; then
  php artisan key:generate --force
fi

php artisan migrate --force
php artisan magnet:doctor || true

# Keep the database in sync with aria2 even when nobody has a page open.
( while true; do php artisan magnet:sync >/dev/null 2>&1 || true; sleep 20; done ) &

echo "Magnet Downloader ready: http://localhost:8000"
exec "$@"
