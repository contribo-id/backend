#!/bin/sh
# Menyiapkan container development. Sengaja TIDAK menjalankan migration.
set -e

# vendor/ berada di named volume, sehingga kosong pada pemakaian pertama.
if [ ! -f vendor/autoload.php ]; then
    composer install --no-interaction
fi

# File dari host ter-mount sebagai milik root, padahal Apache berjalan sebagai www-data.
chown -R www-data:www-data storage bootstrap/cache

exec "$@"
