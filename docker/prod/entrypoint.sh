#!/bin/sh
# Cache dibuat saat container start karena nilainya bergantung pada environment variable runtime.
# Sengaja TIDAK menjalankan migration: itu langkah manual saat rilis.
set -e

php artisan config:cache
php artisan route:cache
php artisan view:cache

exec "$@"
