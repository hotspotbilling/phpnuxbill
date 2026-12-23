#!/bin/sh
# Starts the web server once the mounted PHPNuxBill folder is ready to be served.
set -e
cd /var/www/html

if [ ! -f index.php ] || [ ! -f init.php ]; then
    echo "PHPNuxBill's files are not in the mounted folder (APP_DIR in .env). Put the code there, then start again." >&2
    exit 1
fi

# PHPNuxBill writes into its own folders (the updater, the Marketplace, uploads, caches, language files): the web server's
# user (www-data) must own them, and everything in them (a folder of theirs can still hold files copied in by root, such as
# system/autoload after an update made as root). The folders it writes at runtime are made first, so they are checked too.
for d in system/cache system/logs system/uploads ui/compiled ui/cache; do
    mkdir -p "$d"
done
if [ -n "$(find . ! -user www-data -print -quit)" ]; then
    echo "Giving the PHPNuxBill folder to www-data, so the updater and the Marketplace can write to it."
    chown -R www-data:www-data .
fi

exec docker-php-entrypoint "$@"
