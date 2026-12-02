#!/bin/sh
set -e

WP="wp --path=/var/www/html"

echo "[woo-setup] Waiting for WordPress files and wp-config.php..."
i=0
while [ ! -f /var/www/html/wp-config.php ] && [ $i -lt 60 ]; do
  i=$((i + 1))
  sleep 2
done

if [ ! -f /var/www/html/wp-config.php ]; then
  echo "[woo-setup] ERROR: wp-config.php not created in time."
  exit 1
fi

echo "[woo-setup] Waiting for MySQL connection from PHP mysqli..."
i=0
until php -r 'exit(@mysqli_connect("woo-db", getenv("WORDPRESS_DB_USER"), getenv("WORDPRESS_DB_PASSWORD"), getenv("WORDPRESS_DB_NAME")) ? 0 : 1);' >/dev/null 2>&1; do
  i=$((i + 1))
  if [ $i -gt 45 ]; then
    echo "[woo-setup] ERROR: Database not reachable."
    exit 1
  fi
  sleep 2
done

if ! $WP core is-installed >/dev/null 2>&1; then
  echo "[woo-setup] Installing WordPress (SDBO Market) at ${WP_URL}..."
  $WP core install \
    --url="${WP_URL}" \
    --title="${WP_TITLE:-SDBO Market}" \
    --admin_user="${WP_ADMIN_USER}" \
    --admin_password="${WP_ADMIN_PASSWORD}" \
    --admin_email="${WP_ADMIN_EMAIL}" \
    --skip-email

  echo "[woo-setup] Installing French language pack..."
  $WP language core install fr_FR --activate || true
  $WP option update blogdescription "Votre quotidien, bien équipé."
  $WP option update timezone_string "Africa/Casablanca"
  $WP option update date_format "d/m/Y"
  $WP option update time_format "H:i"
else
  echo "[woo-setup] WordPress is already installed."
fi

# Ensure pretty permalinks & Apache .htaccess
$WP rewrite structure '/%postname%/' --hard || true
if [ ! -f /var/www/html/.htaccess ]; then
  cat << 'EOF' > /var/www/html/.htaccess
# BEGIN WordPress
<IfModule mod_rewrite.c>
RewriteEngine On
RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]
RewriteBase /
RewriteRule ^index\.php$ - [L]
RewriteCond %{REQUEST_FILENAME} !-f
RewriteCond %{REQUEST_FILENAME} !-d
RewriteRule . /index.php [L]
</IfModule>
# END WordPress
EOF
fi

# Install & activate WooCommerce
if ! $WP plugin is-installed woocommerce >/dev/null 2>&1; then
  echo "[woo-setup] Installing WooCommerce..."
  $WP plugin install woocommerce --activate
else
  $WP plugin activate woocommerce || true
fi

# Install French translations for WooCommerce
$WP language plugin install woocommerce fr_FR || true

# Activate custom SDBO Market theme and core plugin
echo "[woo-setup] Activating sdbo-market theme and sdbo-market-core plugin..."
$WP theme activate sdbo-market
$WP plugin activate sdbo-market-core

# Seed SDBO Market v2.7.2 catalog, settings, pages, shipping & COD
echo "[woo-setup] Seeding SDBO Market v2.7.2 catalog..."
$WP eval 'if (class_exists("SDBO_Seeder")) { SDBO_Seeder::run(); }'

$WP rewrite flush --hard || true

echo "[woo-setup] SDBO Market WooCommerce setup complete! Open ${WP_URL}"
