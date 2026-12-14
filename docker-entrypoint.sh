#!/usr/bin/env bash
set -e

PORT_TO_USE="${PORT:-80}"

# Adapt Apache port dynamically for cloud PaaS providers (Render, Railway, Fly.io, etc.)
if [ "$PORT_TO_USE" != "80" ]; then
    sed -i "s/Listen 80/Listen ${PORT_TO_USE}/g" /etc/apache2/ports.conf
    sed -i "s/<VirtualHost \*:80>/<VirtualHost *:${PORT_TO_USE}>/g" /etc/apache2/sites-available/000-default.conf
fi

# Ensure SQLite database directory and file are writable by www-data
DB_PATH="${APP_DB_PATH:-/var/www/html/inventory.db}"
DB_DIR="$(dirname "$DB_PATH")"
mkdir -p "$DB_DIR"
chown -R www-data:www-data "$DB_DIR"
if [ -f "$DB_PATH" ]; then
    chown www-data:www-data "$DB_PATH"
    chmod 664 "$DB_PATH"
fi

# Auto-start Telegram polling worker if bot_token & auto_start_bot are configured
su -s /bin/sh www-data -c 'php -r "
require \"/var/www/html/php_src/Config.php\";
require \"/var/www/html/php_src/BotProcessManager.php\";
\$db = new InventoryDatabase();
\$s = \$db->loadSettings();
if (!empty(\$s[\"auto_start_bot\"]) && trim((string)\$s[\"bot_token\"]) !== \"\") {
    (new BotProcessManager(\$db))->start();
}
"' || true

exec apache2-foreground
