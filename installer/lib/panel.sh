#!/usr/bin/env bash
# Stage: panel – deploy the DokyPanel Laravel application, its database,
# PHP-FPM pool and the scheduler cron job.

stage_panel() {
    ensure_dokypanel_user
    apt_prepare
    if ! command -v composer >/dev/null 2>&1; then
        log "Composer telepítése"
        curl -fsSL https://getcomposer.org/installer -o /tmp/composer-setup.php
        php "/tmp/composer-setup.php" --install-dir=/usr/local/bin --filename=composer --quiet
        rm -f /tmp/composer-setup.php
    fi

    # ---------- database credentials ----------
    local db_name="dokypanel" db_user="dokypanel" db_pass
    if [[ -f "$CONF_DIR/panel.env" ]]; then
        # shellcheck disable=SC1091
        source "$CONF_DIR/panel.env"
        db_pass="${PANEL_DB_PASS:-}"
    fi
    if [[ -z "${db_pass:-}" ]]; then
        db_pass="$(gen_password 32)"
        write_conf "$CONF_DIR/panel.env" 0600 root:root <<EOF
PANEL_DB_NAME=${db_name}
PANEL_DB_USER=${db_user}
PANEL_DB_PASS=${db_pass}
EOF
    fi

    log "Adatbázis előkészítése (${db_name})"
    mariadb <<SQL >>"$LOG_FILE" 2>&1
CREATE DATABASE IF NOT EXISTS \`${db_name}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '${db_user}'@'localhost' IDENTIFIED BY '${db_pass}';
ALTER USER '${db_user}'@'localhost' IDENTIFIED BY '${db_pass}';
GRANT ALL PRIVILEGES ON \`${db_name}\`.* TO '${db_user}'@'localhost';
FLUSH PRIVILEGES;
SQL

    # ---------- deploy application files ----------
    log "DokyPanel alkalmazás telepítése ide: $PANEL_DIR"
    install -d -m 0750 -o root -g dokypanel "$PANEL_DIR"
    rsync -a --delete \
        --exclude '.env' --exclude 'vendor/' --exclude 'node_modules/' --exclude '.git/' \
        --exclude 'storage/logs/*' --exclude 'storage/framework/cache/data/*' \
        --exclude 'storage/framework/sessions/*' --exclude 'storage/framework/views/*' \
        --exclude 'storage/framework/testing/*' --exclude 'bootstrap/cache/*.php' \
        --exclude 'public/storage' --exclude 'database/database.sqlite' \
        "$REPO_DIR/panel/" "$PANEL_DIR/" >>"$LOG_FILE" 2>&1 || die "rsync sikertelen"

    log "Composer függőségek telepítése (production)"
    (
        cd "$PANEL_DIR"
        COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader --no-progress
    ) >>"$LOG_FILE" 2>&1 || die "composer install sikertelen"

    # ---------- .env ----------
    log "Környezeti fájl (.env) írása"
    local app_key=""
    if [[ -f "$PANEL_DIR/.env" ]]; then
        app_key="$(grep -E '^APP_KEY=base64:' "$PANEL_DIR/.env" | head -n1 | cut -d= -f2- || true)"
    fi
    if [[ -z "$app_key" ]]; then
        app_key="base64:$(openssl rand -base64 32)"
    fi
    write_conf "$PANEL_DIR/.env" 0640 root:dokypanel <<EOF
APP_NAME=DokyPanel
APP_ENV=production
APP_KEY=${app_key}
APP_DEBUG=false
APP_URL=https://${PANEL_HOST}
APP_TIMEZONE=${TIMEZONE}
APP_LOCALE=hu
APP_FALLBACK_LOCALE=en
APP_FAKER_LOCALE=hu_HU
APP_MAINTENANCE_DRIVER=file
BCRYPT_ROUNDS=12
LOG_CHANNEL=single
LOG_STACK=single
LOG_DEPRECATIONS_CHANNEL=null
LOG_LEVEL=warning
DB_CONNECTION=mysql
DB_HOST=localhost
DB_PORT=3306
DB_DATABASE=${db_name}
DB_USERNAME=${db_user}
DB_PASSWORD=${db_pass}
SESSION_DRIVER=redis
SESSION_LIFETIME=120
SESSION_ENCRYPT=true
SESSION_PATH=/
SESSION_DOMAIN=null
SESSION_SECURE_COOKIE=true
SESSION_HTTP_ONLY=true
SESSION_SAME_SITE=lax
BROADCAST_CONNECTION=log
FILESYSTEM_DISK=local
QUEUE_CONNECTION=database
CACHE_STORE=redis
REDIS_CLIENT=predis
REDIS_HOST=127.0.0.1
REDIS_PASSWORD=null
REDIS_PORT=6379
MAIL_MAILER=log
MAIL_FROM_ADDRESS="noreply@${SERVER_HOSTNAME}"
MAIL_FROM_NAME="\${APP_NAME}"
DOKYPANEL_PANEL_HOST=${PANEL_HOST}
DOKYPANEL_AGENT_SOCKET=/run/dokypanel/agent.sock
DOKYPANEL_AGENT_TOKEN_FILE=${CONF_DIR}/agent.token
EOF

    log "Jogosultságok beállítása"
    chown -R root:dokypanel "$PANEL_DIR"
    chmod -R o-rwx "$PANEL_DIR"
    chmod -R g+rX "$PANEL_DIR"
    # Apache (www-data) only gets traverse (--x) on the parent directories and
    # read access to public/ via ACLs. Everything else (.env, source, vendor)
    # stays unreadable and unlistable for other users.
    chmod 0750 /opt/dokypanel "$PANEL_DIR"
    if command -v setfacl >/dev/null 2>&1; then
        setfacl -m u:www-data:--x /opt/dokypanel "$PANEL_DIR"
        setfacl -R -m u:www-data:rX "$PANEL_DIR/public"
    else
        warn "Az acl csomag hiányzik, a www-data nem tudja elérni a public/ könyvtárat."
    fi
    chown -R dokypanel:dokypanel "$PANEL_DIR/storage" "$PANEL_DIR/bootstrap/cache"
    chmod -R u+rwX,g+rwX "$PANEL_DIR/storage" "$PANEL_DIR/bootstrap/cache"
    chmod 0640 "$PANEL_DIR/.env"

    log "Adatbázis migrációk futtatása"
    (
        cd "$PANEL_DIR"
        sudo -u dokypanel -- /usr/bin/php8.4 artisan migrate --force
        sudo -u dokypanel -- /usr/bin/php8.4 artisan config:cache
        sudo -u dokypanel -- /usr/bin/php8.4 artisan route:cache
        sudo -u dokypanel -- /usr/bin/php8.4 artisan view:cache
    ) >>"$LOG_FILE" 2>&1 || die "Laravel artisan parancs sikertelen (részletek: $LOG_FILE)"

    # ---------- admin account (fresh installs only) ----------
    # Existing accounts, their e-mail address, password and 2FA settings are never
    # touched by the installer: the panel user manages them in the UI.
    local cred_file="$CONF_DIR/credentials.txt" user_count="0"
    user_count="$(mariadb -N -B -e "SELECT COUNT(*) FROM \`${db_name}\`.users" 2>/dev/null || echo 0)"
    if [[ "${user_count:-0}" == "0" ]]; then
        local panel_email="${ADMIN_EMAIL:-admin@${PANEL_HOST}}"
        local panel_pass
        panel_pass="$(gen_password 20)"
        (
            cd "$PANEL_DIR"
            sudo -u dokypanel -- /usr/bin/php8.4 artisan dokypanel:admin --email="$panel_email" --name="${ADMIN_NAME:-Admin}" --password="$panel_pass"
        ) >>"$LOG_FILE" 2>&1 || die "Admin fiók létrehozása sikertelen"
        write_conf "$cred_file" 0600 root:root <<EOF
PANEL_URL=https://${PANEL_HOST}
PANEL_EMAIL=${panel_email}
PANEL_PASSWORD=${panel_pass}
EOF
        log "Kezdeti admin fiók létrehozva: ${panel_email}"
    else
        log "Már létezik felhasználó (${user_count}) – a kezdeti admin fiók nem jön létre újra, a meglévő beállítások (e-mail, jelszó, 2FA) érintetlenek maradnak."
    fi

    # ---------- PHP-FPM pool ----------
    log "PHP-FPM pool (dokypanel) beállítása"
    write_conf "/etc/php/${DEFAULT_PHP}/fpm/pool.d/dokypanel.conf" 0644 root:root <<EOF
[dokypanel]
user = dokypanel
group = dokypanel
listen = /run/php/dokypanel.sock
listen.owner = dokypanel
listen.group = www-data
listen.mode = 0660

pm = dynamic
pm.max_children = 8
pm.start_servers = 2
pm.min_spare_servers = 1
pm.max_spare_servers = 4
pm.max_requests = 500

chdir = ${PANEL_DIR}
request_terminate_timeout = 120s

php_admin_value[error_log] = ${LOG_DIR}/panel-php.log
php_admin_flag[log_errors] = on
php_admin_flag[display_errors] = off
php_admin_value[memory_limit] = 256M
php_admin_value[upload_max_filesize] = 16M
php_admin_value[post_max_size] = 20M
php_admin_value[max_execution_time] = 120
php_admin_value[expose_php] = Off
php_admin_value[open_basedir] = ${PANEL_DIR}:/tmp:/usr/share/php:/var/lib/php/sessions:${CONF_DIR}:/run/dokypanel
php_admin_value[session.save_path] = /var/lib/php/sessions
php_admin_flag[opcache.enable] = on
EOF
    "/usr/sbin/php-fpm${DEFAULT_PHP}" -t >>"$LOG_FILE" 2>&1 || die "php-fpm konfiguráció teszt sikertelen"
    run_quiet systemctl restart "php${DEFAULT_PHP}-fpm"
    chown dokypanel:dokypanel "$LOG_DIR"
    chmod 0750 "$LOG_DIR"

    # ---------- scheduler cron ----------
    write_conf /etc/cron.d/dokypanel 0644 root:root <<EOF
SHELL=/bin/sh
PATH=/usr/local/sbin:/usr/local/bin:/sbin:/bin:/usr/sbin:/usr/bin
* * * * * dokypanel /usr/bin/php${DEFAULT_PHP} ${PANEL_DIR}/artisan schedule:run >> /dev/null 2>&1
EOF
    log "Panel alkalmazás telepítve."
}
