#!/usr/bin/env bash
# Stage: panel – deploy the DokyPanel Laravel application, its database,
# PHP-FPM pool and the scheduler cron job.

stage_panel() {
    ensure_dokypanel_user
    ensure_dokypanel_pma_user
    local pma_session_dir="/var/lib/php/dokypanel-pma-sessions"
    apt_prepare
    if ! command -v composer >/dev/null 2>&1; then
        log "Composer telepítése"
        local composer_tmp composer_sig composer_hash
        composer_tmp="$(mktemp /tmp/composer-setup.XXXXXX.php)"
        composer_sig="$(curl -fsSL https://composer.github.io/installer.sig | tr -d '\r\n')" || { rm -f "$composer_tmp"; die "A Composer installer aláírásának letöltése sikertelen"; }
        curl -fsSL https://getcomposer.org/installer -o "$composer_tmp" || { rm -f "$composer_tmp"; die "A Composer installer letöltése sikertelen"; }
        composer_hash="$(sha384sum "$composer_tmp" | awk '{print $1}')"
        if [[ -z "$composer_sig" || "$composer_hash" != "$composer_sig" ]]; then
            rm -f "$composer_tmp"
            die "A Composer installer SHA384 ellenőrzése sikertelen"
        fi
        php "$composer_tmp" --install-dir=/usr/local/bin --filename=composer --quiet || { rm -f "$composer_tmp"; die "A Composer telepítése sikertelen"; }
        rm -f "$composer_tmp"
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
        --exclude 'storage/framework/testing/*' --exclude 'storage/framework/down' --exclude 'bootstrap/cache/*.php' \
        --exclude 'public/storage' --exclude 'database/*.sqlite*' --exclude 'storage/app/*' \
        --exclude 'storage/pail/*' --exclude '.env.*' \
        "$REPO_DIR/panel/" "$PANEL_DIR/" >>"$LOG_FILE" 2>&1 || die "rsync sikertelen"

    log "Composer függőségek telepítése (production)"
    (
        cd "$PANEL_DIR"
        # systemd-run / cron környezetben lehet, hogy nincs HOME beállítva.
        export HOME="${HOME:-/root}"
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
    configure_redis_auth
    local redis_pass="$REDIS_PASS"
    if [[ "$REDIS_CHANGED" == "1" ]]; then
        run_quiet systemctl restart redis-server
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
REDIS_PASSWORD=${redis_pass}
REDIS_PORT=6379
MAIL_MAILER=log
MAIL_FROM_ADDRESS="noreply@${SERVER_HOSTNAME}"
MAIL_FROM_NAME="\${APP_NAME}"
DOKYPANEL_PANEL_HOST=${PANEL_HOST}
DOKYPANEL_SERVER_HOSTNAME=${SERVER_HOSTNAME}
DOKYPANEL_AGENT_SOCKET=/run/dokypanel/agent.sock
DOKYPANEL_PMA_ENV=${CONF_DIR}/pma.env
DOKYPANEL_PMA_SESSION_PATH=${pma_session_dir}
DOKYPANEL_AGENT_TOKEN_FILE=${CONF_DIR}/agent.token
DOKYPANEL_AUTH_LOG=${LOG_DIR}/auth.log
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
            printf '%s\n' "$panel_pass" | sudo -u dokypanel -- /usr/bin/php8.4 artisan dokypanel:admin --email="$panel_email" --name="${ADMIN_NAME:-Admin}" --password-stdin
        ) >>"$LOG_FILE" 2>&1 || die "Admin fiók létrehozása sikertelen"
        write_conf "$cred_file" 0600 root:root <<EOF
PANEL_URL=https://${PANEL_HOST}
PANEL_EMAIL=${panel_email}
PANEL_PASSWORD=${panel_pass}
EOF
        # A fő telepítő a záró összegzésben kiírja ezeket.
        # shellcheck disable=SC2034
        INITIAL_ADMIN_EMAIL="$panel_email"
        # shellcheck disable=SC2034
        INITIAL_ADMIN_PASSWORD="$panel_pass"
        log "Admin fiók létrehozva: ${panel_email}"
    else
        log "Már létezik felhasználó (${user_count}) – az admin fiók nem jön létre újra, a meglévő beállítások (e-mail, jelszó, 2FA) érintetlenek maradnak."
    fi

    # ---------- M1: phpMyAdmin, ProFTPD (SQL + FTPS), service DB users ----------
    local pma_pass="" ftp_pass=""
    if [[ -f "$CONF_DIR/pma.env" ]]; then
        # shellcheck disable=SC1091
        source "$CONF_DIR/pma.env"
        pma_pass="${PMA_DB_PASS:-}"
    fi
    if [[ -z "$pma_pass" ]]; then
        pma_pass="$(gen_password 32)"
        write_conf "$CONF_DIR/pma.env" 0640 root:dokypanel <<EOF
PMA_DB_USER=dokypanel_pma
PMA_DB_PASS=${pma_pass}
EOF
    fi
    if [[ -f "$CONF_DIR/ftp.env" ]]; then
        # shellcheck disable=SC1091
        source "$CONF_DIR/ftp.env"
        ftp_pass="${FTP_DB_PASS:-}"
    fi
    if [[ -z "$ftp_pass" ]]; then
        ftp_pass="$(gen_password 32)"
        write_conf "$CONF_DIR/ftp.env" 0600 root:root <<EOF
FTP_DB_USER=dokypanel_ftp
FTP_DB_PASS=${ftp_pass}
EOF
    fi

    log "MariaDB szolgáltatás-fiókok (phpMyAdmin, ProFTPD)"
    mariadb <<SQL >>"$LOG_FILE" 2>&1
CREATE USER IF NOT EXISTS 'dokypanel_pma'@'localhost' IDENTIFIED BY '${pma_pass}';
ALTER USER 'dokypanel_pma'@'localhost' IDENTIFIED BY '${pma_pass}';
REVOKE ALL PRIVILEGES, GRANT OPTION FROM 'dokypanel_pma'@'localhost';
CREATE USER IF NOT EXISTS 'dokypanel_ftp'@'localhost' IDENTIFIED BY '${ftp_pass}';
ALTER USER 'dokypanel_ftp'@'localhost' IDENTIFIED BY '${ftp_pass}';
GRANT SELECT ON \`${db_name}\`.\`ftp_users\` TO 'dokypanel_ftp'@'localhost';
FLUSH PRIVILEGES;
SQL
    # A phpMyAdmin csak a panelen kezelt felhasználói adatbázisokra kap hozzáférést,
    # a panel saját és a rendszer-sémákra nem. Az új adatbázisok grantját az agent adja.
    local user_db
    while IFS= read -r user_db; do
        [[ "$user_db" =~ ^[a-z][a-z0-9_]{1,31}$ ]] || continue
        mariadb -e "GRANT ALL PRIVILEGES ON \`${user_db}\`.* TO 'dokypanel_pma'@'localhost';" >>"$LOG_FILE" 2>&1 \
            || warn "A phpMyAdmin jogosultságának beállítása sikertelen (${user_db})"
    done < <(mariadb -N -B -e "SELECT name FROM \`${db_name}\`.\`databases\`" 2>/dev/null || true)
    mariadb -e "FLUSH PRIVILEGES;" >>"$LOG_FILE" 2>&1 || true

    log "ProFTPD virtuális FTP (MariaDB + FTPS) beállítása"
    sed -i -E 's/^#LoadModule mod_sql\.c/LoadModule mod_sql.c/; s/^#LoadModule mod_sql_mysql\.c/LoadModule mod_sql_mysql.c/; s/^#LoadModule mod_tls\.c/LoadModule mod_tls.c/' /etc/proftpd/modules.conf
    install -d -m 0750 -o proftpd -g nogroup /etc/proftpd/tls
    install -d -m 0750 -o proftpd -g nogroup /var/log/proftpd
    if [[ ! -s /etc/proftpd/tls/ftp.key ]]; then
        openssl req -x509 -nodes -newkey rsa:2048 -days 3650 -subj "/CN=${SERVER_HOSTNAME}" \
            -addext "subjectAltName=DNS:${SERVER_HOSTNAME},DNS:mail.${SERVER_HOSTNAME},DNS:ftp.${SERVER_HOSTNAME},DNS:${PANEL_HOST}" \
            -keyout /etc/proftpd/tls/ftp.key -out /etc/proftpd/tls/ftp.crt >>"$LOG_FILE" 2>&1 || die "ProFTPD TLS tanúsítvány generálás sikertelen"
        chown proftpd:nogroup /etc/proftpd/tls/ftp.key /etc/proftpd/tls/ftp.crt
        chmod 0640 /etc/proftpd/tls/ftp.key
        chmod 0644 /etc/proftpd/tls/ftp.crt
    fi
    # A meglévő kulcs jogosultságát is szigorítjuk (a régi telepítések 0644-et kaptak).
    chown proftpd:nogroup /etc/proftpd/tls/ftp.key /etc/proftpd/tls/ftp.crt
    chmod 0640 /etc/proftpd/tls/ftp.key
    chmod 0644 /etc/proftpd/tls/ftp.crt
    write_conf /etc/proftpd/sql.conf 0600 proftpd:nogroup <<EOF
# DokyPanel – ProFTPD SQL hitelesítés (virtuális felhasználók a panel adatbázisából)
SQLBackend mysql
SQLConnectInfo ${db_name}@localhost ${FTP_DB_USER:-dokypanel_ftp} ${ftp_pass}
SQLAuthTypes Crypt
SQLAuthenticate users
SQLUserInfo ftp_users username password uid gid homedir shell
SQLUserWhereClause "active = 1"
SQLMinID 500
EOF
    write_conf /etc/proftpd/proftpd.conf 0644 root:root <<'EOF'
# DokyPanel által kezelt ProFTPD konfiguráció – ne szerkeszd kézzel.
ServerName "DokyPanel FTP"
ServerType standalone
DefaultServer on
Port 21
UseIPv6 off

Include /etc/proftpd/modules.conf

User proftpd
Group nogroup
Umask 022 022
AllowOverwrite on

TimeoutNoTransfer 600
TimeoutStalled 600
TimeoutIdle 1200
AllowStoreRestart on
AllowRetrieveRestart on
DeleteAbortedStores on

TransferLog /var/log/proftpd/xferlog
SystemLog /var/log/proftpd/proftpd.log
SyslogLevel info
WtmpLog off

RequireValidShell off
AuthPAM off
AuthOrder mod_sql.c
Include /etc/proftpd/sql.conf

# Virtuális felhasználók a saját weboldal-könyvtárukba zárva
DefaultRoot ~

# FTPS: titkosított kapcsolat kötelező
<IfModule mod_tls.c>
    TLSEngine on
    TLSLog /var/log/proftpd/tls.log
    TLSProtocol TLSv1.2 TLSv1.3
    TLSRSACertificateFile /etc/proftpd/tls/ftp.crt
    TLSRSACertificateKeyFile /etc/proftpd/tls/ftp.key
    TLSCipherSuite HIGH:!aNULL:!MD5
    TLSVerifyClient off
    TLSRequired on
    # Allow clients that do not reuse the control-channel TLS session on the data channel
    TLSOptions NoSessionReuseRequired
</IfModule>

PassivePorts 40110 40210
EOF
    proftpd -t >>"$LOG_FILE" 2>&1 || die "proftpd konfiguráció teszt sikertelen"
    run_quiet systemctl restart proftpd

    log "fail2ban hardening, ProFTPD és panel auth jail"
    install -d -m 0750 -o dokypanel -g dokypanel "$LOG_DIR"
    touch "$LOG_DIR/auth.log"
    chown dokypanel:dokypanel "$LOG_DIR/auth.log"
    chmod 0640 "$LOG_DIR/auth.log"
    configure_fail2ban_hardening
    write_conf /etc/fail2ban/filter.d/dokypanel-auth.conf 0644 root:root <<'EOF'
[Definition]
failregex = ^\s*auth\.(?:failed|2fa_failed) ip=<HOST> email=
ignoreregex =
EOF
    write_conf /etc/fail2ban/jail.d/dokypanel-auth.conf 0644 root:root <<'EOF'
[dokypanel-auth]
enabled = true
filter = dokypanel-auth
backend = auto
logpath = /var/log/dokypanel/auth.log
port = http,https
maxretry = 10
findtime = 10m
EOF
    write_conf /etc/fail2ban/jail.d/dokypanel-proftpd.conf 0644 root:root <<'EOF'
[proftpd]
enabled = true
filter = proftpd
logpath = /var/log/proftpd/proftpd.log
backend = auto
maxretry = 5
findtime = 10m
EOF
    write_conf /etc/logrotate.d/dokypanel-auth 0644 root:root <<'EOF'
/var/log/dokypanel/auth.log {
    weekly
    rotate 8
    compress
    missingok
    notifempty
    copytruncate
    create 0640 dokypanel dokypanel
}
EOF
    if command -v fail2ban-client >/dev/null 2>&1; then
        if ! systemctl restart fail2ban >>"$LOG_FILE" 2>&1; then
            warn "A fail2ban újraindítása sikertelen"
        fi
    fi

    log "phpMyAdmin 5.2.3 telepítése"
    local pma_ver="5.2.3"
    if [[ ! -f /usr/share/phpmyadmin/index.php ]]; then
        local tmpd
        tmpd="$(mktemp -d)"
        curl -fsSL "https://files.phpmyadmin.net/phpMyAdmin/${pma_ver}/phpMyAdmin-${pma_ver}-all-languages.tar.gz" -o "$tmpd/pma.tar.gz" || die "phpMyAdmin letöltés sikertelen"
        curl -fsSL "https://files.phpmyadmin.net/phpMyAdmin/${pma_ver}/phpMyAdmin-${pma_ver}-all-languages.tar.gz.sha256" -o "$tmpd/pma.sha256" || { rm -rf "$tmpd"; die "phpMyAdmin SHA256 ellenőrzőösszeg letöltése sikertelen"; }
        local pma_sha
        pma_sha="$(awk 'NF {print tolower($1); exit}' "$tmpd/pma.sha256")"
        if [[ ! "$pma_sha" =~ ^[0-9a-f]{64}$ ]]; then
            rm -rf "$tmpd"
            die "phpMyAdmin SHA256 ellenőrzőösszeg érvénytelen"
        fi
        (cd "$tmpd" && printf '%s  pma.tar.gz\n' "$pma_sha" | sha256sum -c - >>"$LOG_FILE" 2>&1) || { rm -rf "$tmpd"; die "phpMyAdmin SHA256 ellenőrzés sikertelen"; }
        rm -rf /usr/share/phpmyadmin
        mkdir -p /usr/share/phpmyadmin
        tar -xzf "$tmpd/pma.tar.gz" -C /usr/share/phpmyadmin --strip-components=1 || die "phpMyAdmin kicsomagolás sikertelen"
        rm -rf "$tmpd"
        chown -R root:root /usr/share/phpmyadmin
        find /usr/share/phpmyadmin -type d -exec chmod 0755 {} +
        find /usr/share/phpmyadmin -type f -exec chmod 0644 {} +
    fi
    install -d -m 0750 -o root -g dokypanel-pma /etc/phpmyadmin
    chown root:dokypanel-pma /etc/phpmyadmin
    chmod 0750 /etc/phpmyadmin
    install -d -m 0755 -o root -g root /var/lib/phpmyadmin
    install -d -m 0700 -o dokypanel-pma -g dokypanel-pma /var/lib/phpmyadmin/tmp
    install -d -m 0750 -o dokypanel-pma -g dokypanel-pma /var/lib/phpmyadmin/log
    chown -R dokypanel-pma:dokypanel-pma /var/lib/phpmyadmin/tmp /var/lib/phpmyadmin/log
    chmod 0700 /var/lib/phpmyadmin/tmp
    chmod 0750 /var/lib/phpmyadmin/log
    # A phpMyAdmin signon session közös, csoport-jogosultságú könyvtárban van:
    # a panel (dokypanel) írja, a phpMyAdmin pool (dokypanel-pma) olvassa/írja.
    install -d -m 2770 -o root -g dokypanel-pma "$pma_session_dir"
    chown root:dokypanel-pma "$pma_session_dir"
    chmod 2770 "$pma_session_dir"
    local blowfish=""
    if [[ -f /etc/phpmyadmin/config.inc.php ]]; then
        blowfish="$(grep -oP "blowfish_secret'\] = '\\K[^']+" /etc/phpmyadmin/config.inc.php || true)"
    fi
    [[ -z "$blowfish" ]] && blowfish="$(gen_secret 32)"
    write_conf /etc/phpmyadmin/config.inc.php 0640 root:dokypanel-pma <<EOF
<?php
declare(strict_types=1);

// DokyPanel által generált phpMyAdmin konfiguráció – ne szerkeszd kézzel.
\$cfg['blowfish_secret'] = '${blowfish}';
\$cfg['TempDir'] = '/var/lib/phpmyadmin/tmp';
\$cfg['UploadDir'] = '';
\$cfg['SaveDir'] = '';
\$cfg['PmaNoRelation_DisableWarning'] = true;
\$cfg['VersionCheck'] = false;
\$cfg['SendErrorReports'] = 'never';

\$i = 0;
\$i++;
\$cfg['Servers'][\$i]['host'] = '127.0.0.1';
\$cfg['Servers'][\$i]['port'] = '3306';
\$cfg['Servers'][\$i]['auth_type'] = 'signon';
\$cfg['Servers'][\$i]['SignonSession'] = 'dokypanel_pma';
\$cfg['Servers'][\$i]['SignonURL'] = 'https://${PANEL_HOST}/login';
\$cfg['Servers'][\$i]['LogoutURL'] = 'https://${PANEL_HOST}/';
\$cfg['Servers'][\$i]['SignonCookieParams'] = [
    'lifetime' => 0,
    'path' => '/phpmyadmin',
    'domain' => '',
    'secure' => true,
    'httponly' => true,
    'samesite' => 'Lax',
];
\$cfg['Servers'][\$i]['AllowNoPassword'] = false;
\$cfg['Servers'][\$i]['compress'] = false;
\$cfg['Servers'][\$i]['AllowRoot'] = false;
EOF
    chown root:dokypanel-pma /etc/phpmyadmin/config.inc.php
    chmod 0640 /etc/phpmyadmin/config.inc.php
    ln -sfn /etc/phpmyadmin/config.inc.php /usr/share/phpmyadmin/config.inc.php

    # ---------- PHP-FPM pool ----------
    local fpm_pool_dir="/etc/php/${DEFAULT_PHP}/fpm/pool.d"
    local fpm_bak_dir fpm_pool_file
    fpm_bak_dir="$(mktemp -d /tmp/dokypanel-fpm-pool.XXXXXX)"
    for fpm_pool_file in dokypanel.conf dokypanel-pma.conf; do
        if [[ -f "$fpm_pool_dir/$fpm_pool_file" ]]; then
            cp -a "$fpm_pool_dir/$fpm_pool_file" "$fpm_bak_dir/$fpm_pool_file"
        fi
    done
    restore_fpm_pools() {
        local f
        for f in dokypanel.conf dokypanel-pma.conf; do
            if [[ -f "$fpm_bak_dir/$f" ]]; then
                cp -a "$fpm_bak_dir/$f" "$fpm_pool_dir/$f"
            else
                rm -f "$fpm_pool_dir/$f"
            fi
        done
        rm -rf "$fpm_bak_dir"
    }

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
pm.start_servers = 1
pm.min_spare_servers = 1
pm.max_spare_servers = 2
pm.max_requests = 500

chdir = ${PANEL_DIR}
request_terminate_timeout = 300s

php_admin_value[error_log] = ${LOG_DIR}/panel-php.log
php_admin_flag[log_errors] = on
php_admin_flag[display_errors] = off
php_admin_value[memory_limit] = 512M
php_admin_value[upload_max_filesize] = 64M
php_admin_value[post_max_size] = 64M
php_admin_value[max_execution_time] = 300
php_admin_value[expose_php] = Off
php_admin_value[open_basedir] = ${PANEL_DIR}:/tmp:/usr/share/php:/var/lib/php/sessions:${CONF_DIR}:/run/dokypanel:${pma_session_dir}:${LOG_DIR}
; A phpMyAdmin signon sessionnek a közös, csoportosított könyvtárba kell kerülnie:
; a php_admin_value miatt a kódban lévő session_save_path() nem tudná átállítani.
php_admin_value[session.save_path] = ${pma_session_dir}
php_admin_flag[opcache.enable] = on
EOF

    log "PHP-FPM pool (dokypanel-pma / phpMyAdmin) beállítása"
    write_conf "/etc/php/${DEFAULT_PHP}/fpm/pool.d/dokypanel-pma.conf" 0644 root:root <<EOF
[dokypanel-pma]
user = dokypanel-pma
group = dokypanel-pma
listen = /run/php/dokypanel-pma.sock
listen.owner = dokypanel-pma
listen.group = www-data
listen.mode = 0660

pm = dynamic
pm.max_children = 4
pm.start_servers = 1
pm.min_spare_servers = 1
pm.max_spare_servers = 1
pm.max_requests = 500

chdir = /usr/share/phpmyadmin
request_terminate_timeout = 300s

php_admin_value[error_log] = /var/lib/phpmyadmin/log/php-error.log
php_admin_flag[log_errors] = on
php_admin_flag[display_errors] = off
php_admin_value[memory_limit] = 512M
php_admin_value[upload_max_filesize] = 64M
php_admin_value[post_max_size] = 64M
php_admin_value[max_execution_time] = 300
php_admin_value[expose_php] = Off
php_admin_value[open_basedir] = /usr/share/phpmyadmin:/etc/phpmyadmin:/var/lib/phpmyadmin:${pma_session_dir}:/tmp:/usr/share/php
php_admin_value[session.save_path] = ${pma_session_dir}
php_admin_flag[opcache.enable] = on
EOF
    local fpm_test_out
    if ! fpm_test_out="$("/usr/sbin/php-fpm${DEFAULT_PHP}" -t 2>&1)"; then
        printf '%s\n' "$fpm_test_out" >>"$LOG_FILE"
        restore_fpm_pools
        local fpm_first_error
        fpm_first_error="$(printf '%s\n' "$fpm_test_out" | grep -m1 -E 'ERROR:' || true)"
        die "php-fpm konfiguráció teszt sikertelen${fpm_first_error:+: ${fpm_first_error}}"
    fi
    printf '%s\n' "$fpm_test_out" >>"$LOG_FILE"
    rm -rf "$fpm_bak_dir"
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
