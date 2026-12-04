#!/usr/bin/env bash
# Install WordPress 7.0 on SQLite when needed, then run the SEO meta box XSS tests.
# The PHP tests exit non-zero while Custom Page Title can break out of its attribute.

set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
CACHE="${WORDPRESS_PATH:-/tmp/bc-douglas-fir-wordpress-7.0}"
DB_DIR="/tmp/bc-douglas-fir-wordpress-7.0-data"
DB_FILE="${DB_DIR}/database.sqlite"

php -m | grep -qi pdo_sqlite || {
	echo "PHP pdo_sqlite is required." >&2
	exit 2
}

if [[ ! -f "${CACHE}/wp-load.php" ]]; then
	tmpdir="$(mktemp -d)"
	curl -fsSL -o "${tmpdir}/wordpress.tar.gz" \
		https://github.com/WordPress/WordPress/archive/refs/tags/7.0.tar.gz
	curl -fsSL -o "${tmpdir}/sqlite.zip" \
		https://github.com/WordPress/sqlite-database-integration/releases/download/v3.1.3/plugin-sqlite-database-integration.zip
	curl -fsSL -o "${tmpdir}/wp-cli.phar" \
		https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar

	mkdir -p "${CACHE}"
	tar -xzf "${tmpdir}/wordpress.tar.gz" -C "${tmpdir}"
	cp -a "${tmpdir}/WordPress-7.0/." "${CACHE}/"

	unzip -q -o "${tmpdir}/sqlite.zip" -d "${tmpdir}"
	rm -rf "${CACHE}/wp-content/plugins/sqlite-database-integration"
	mv "${tmpdir}/plugin-sqlite-database-integration" \
		"${CACHE}/wp-content/plugins/sqlite-database-integration"
	cp "${CACHE}/wp-content/plugins/sqlite-database-integration/db.copy" \
		"${CACHE}/wp-content/db.php"

	mkdir -p "${DB_DIR}"
	cat > "${CACHE}/wp-config.php" <<EOF
<?php
define( 'DB_NAME', 'wordpress' );
define( 'DB_USER', 'wordpress' );
define( 'DB_PASSWORD', 'placeholder-password' );
define( 'DB_HOST', 'localhost' );
define( 'DB_CHARSET', 'utf8' );
define( 'DB_COLLATE', '' );
define( 'DB_ENGINE', 'sqlite' );
define( 'DB_PATH', '${DB_FILE}' );
define( 'AUTH_KEY', 'placeholder-auth-key' );
define( 'SECURE_AUTH_KEY', 'placeholder-secure-auth-key' );
define( 'LOGGED_IN_KEY', 'placeholder-logged-in-key' );
define( 'NONCE_KEY', 'placeholder-nonce-key' );
define( 'AUTH_SALT', 'placeholder-auth-salt' );
define( 'SECURE_AUTH_SALT', 'placeholder-secure-auth-salt' );
define( 'LOGGED_IN_SALT', 'placeholder-logged-in-salt' );
define( 'NONCE_SALT', 'placeholder-nonce-salt' );
\$table_prefix = 'wp_';
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}
require_once ABSPATH . 'wp-settings.php';
EOF

	php "${tmpdir}/wp-cli.phar" --path="${CACHE}" core install \
		--url="http://localhost" \
		--title="SEO XSS tests" \
		--admin_user="seo_admin" \
		--admin_password="placeholder-password" \
		--admin_email="seo-admin@example.com" \
		--skip-email
	rm -rf "${tmpdir}"
fi

export WORDPRESS_PATH="${CACHE}"
php "${ROOT}/tests/seo-meta-box-stored-xss.php"
