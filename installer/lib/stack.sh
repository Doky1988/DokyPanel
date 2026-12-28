#!/usr/bin/env bash
# Stage: stack – PHP versions and the service stack (installed, base configured).
# Deeper, panel-managed service configuration (virtual hosts, zones, mail domains)
# is written by later milestones through the DokyPanel agent.

stage_stack() {
    apt_prepare

    if [[ ! -f /etc/apt/sources.list.d/sury-php.list ]]; then
        log "Sury PHP tároló hozzáadása"
        curl -fsSL https://packages.sury.org/php/apt.gpg -o /usr/share/keyrings/sury-php.gpg
        echo "deb [signed-by=/usr/share/keyrings/sury-php.gpg] https://packages.sury.org/php/ $(. /etc/os-release && echo "$VERSION_CODENAME") main" \
            >/etc/apt/sources.list.d/sury-php.list
        apt_prepare
    fi

    # A Debian 13 stabil tárolója a kiadáskori Rspamd verziót tartja (biztonsági
    # javításokkal), ezért a hivatalos Rspamd tárolót használjuk a friss kiadáshoz.
    if [[ ! -f /etc/apt/sources.list.d/rspamd.list ]]; then
        log "Rspamd hivatalos tároló hozzáadása"
        curl -fsSL https://rspamd.com/apt-stable/gpg.key | gpg --dearmor --yes -o /usr/share/keyrings/rspamd.gpg
        chmod 0644 /usr/share/keyrings/rspamd.gpg
        echo "deb [signed-by=/usr/share/keyrings/rspamd.gpg] https://rspamd.com/apt-stable/ $(. /etc/os-release && echo "$VERSION_CODENAME") main" \
            >/etc/apt/sources.list.d/rspamd.list
        apt_prepare
    fi

    log "PHP verziók telepítése: $PHP_VERSIONS (alapértelmezett: $DEFAULT_PHP)"
    local pkgs=() v ext
    local exts="cli fpm common mysql mbstring xml curl zip intl gd bcmath imap sqlite3 opcache redis readline apcu bz2 gmp imagick ldap mailparse memcached soap tidy xsl"
    exts="$exts ${PHP_EXTS_EXTRA:-}"
    for v in $PHP_VERSIONS; do
        for ext in $exts; do
            if apt-cache show "php${v}-${ext}" >/dev/null 2>&1; then
                pkgs+=("php${v}-${ext}")
            fi
        done
    done
    apt_install -q "${pkgs[@]}"

    local mem_mb apcu_mb db_pool_mb
    mem_mb="$(system_total_mem_mb)"
    apcu_mb="$(apcu_shm_mb "$mem_mb")"
    db_pool_mb="$(db_buffer_pool_mb "$mem_mb")"

    # DokyPanel alapértelmezett OPcache, APCu és realpath beállítások minden PHP verzióhoz.
    for v in $PHP_VERSIONS; do
        if [[ -d "/etc/php/${v}/fpm/conf.d" ]]; then
            write_conf "/etc/php/${v}/fpm/conf.d/99-dokypanel-php.ini" 0644 root:root <<EOF
; DokyPanel – OPcache, APCu és realpath alapbeállítások
opcache.enable=1
opcache.memory_consumption=128
opcache.interned_strings_buffer=16
opcache.max_accelerated_files=10000
opcache.save_comments=1
opcache.revalidate_freq=2
realpath_cache_size=4096k
realpath_cache_ttl=600
apc.shm_size=${apcu_mb}M
apc.enable_cli=1

; DokyPanel – PHP biztonsági alapok
expose_php=Off
display_errors=Off
log_errors=On
session.use_strict_mode=1
session.use_only_cookies=1
session.cookie_httponly=1
session.cookie_samesite=Lax
EOF
            if ! systemctl restart "php${v}-fpm" >>"$LOG_FILE" 2>&1; then
                warn "A php${v}-fpm újraindítása sikertelen a DokyPanel alapbeállítások után"
            fi
        fi
        # Az APCu a CLI-ben (Nextcloud occ/cron) is legyen elérhető.
        if [[ -d "/etc/php/${v}/cli/conf.d" ]]; then
            write_conf "/etc/php/${v}/cli/conf.d/99-dokypanel-php.ini" 0644 root:root <<'EOF'
; DokyPanel – APCu a CLI számára (Nextcloud occ/cron)
apc.enable_cli=1
EOF
        fi
    done

    log "Szolgáltatások telepítése"
    apt_install \
        apache2 apache2-utils ssl-cert \
        bind9 bind9-utils bind9-dnsutils \
        mariadb-server mariadb-client \
        proftpd-core proftpd-mod-mysql proftpd-mod-crypto \
        postfix postfix-mysql \
        dovecot-core dovecot-imapd dovecot-pop3d dovecot-lmtpd dovecot-mysql dovecot-sieve dovecot-managesieved \
        rspamd redis-server \
        clamav clamav-daemon clamav-freshclam \
        certbot

    # Graceful PHP-FPM reload: finish in-flight requests (e.g. the panel request that
    # triggered a website change) instead of terminating workers immediately.
    for v in $PHP_VERSIONS; do
        if [[ -f "/etc/php/${v}/fpm/php-fpm.conf" ]] && ! grep -q '^process_control_timeout' "/etc/php/${v}/fpm/php-fpm.conf"; then
            sed -i '/^\[global\]/a process_control_timeout = 10s' "/etc/php/${v}/fpm/php-fpm.conf"
        fi
    done

    log "PHP CLI alapértelmezett verzió: $DEFAULT_PHP"
    update-alternatives --set php "/usr/bin/php${DEFAULT_PHP}" >>"$LOG_FILE" 2>&1 || true

    # ---------- Apache ----------
    log "Apache modulok beállítása"
    for mod in rewrite headers ssl proxy proxy_fcgi setenvif deflate http2 expires; do
        a2enmod "$mod" >>"$LOG_FILE" 2>&1 || warn "Apache modul nem engedélyezhető: $mod"
    done
    for m in /etc/apache2/mods-enabled/php*.load; do
        [[ -e "$m" ]] || continue
        local modname
        modname="$(basename "$m" .load)"
        a2dismod "$modname" >>"$LOG_FILE" 2>&1 || true
    done
    a2disconf roundcube >>"$LOG_FILE" 2>&1 || true

    # Rövid KeepAlive: kevesebb tétlen Apache kapcsolat nagy párhuzamosságnál.
    write_conf /etc/apache2/conf-available/dokypanel-tuning.conf 0644 root:root <<'EOF'
# DokyPanel – Apache kapcsolatkezelés
KeepAlive On
MaxKeepAliveRequests 100
KeepAliveTimeout 3
EOF
    a2enconf dokypanel-tuning >>"$LOG_FILE" 2>&1 || warn "Az Apache dokypanel-tuning konfiguráció engedélyezése sikertelen"

    # ---------- BIND ----------
    log "BIND alapkonfiguráció"
    local pub_ip
    pub_ip="$(ip -4 -o addr show scope global | awk '{print $4}' | cut -d/ -f1 | head -n1)"
    write_conf /etc/bind/named.conf.options <<EOF
// DokyPanel által kezelt BIND beállítások
acl dokypanel-local {
    127.0.0.1;
    ::1;
};

include "/etc/bind/rndc.key";

controls {
    inet 127.0.0.1 port 953 allow { 127.0.0.1; } keys { "rndc-key"; };
};

options {
    directory "/var/cache/bind";

    listen-on port 53 { 127.0.0.1; ${pub_ip}; };
    listen-on-v6 port 53 { none; };

    recursion yes;
    allow-recursion { dokypanel-local; };
    allow-query { any; };
    allow-query-cache { dokypanel-local; };
    allow-transfer { none; };
    allow-update { none; };

    dnssec-validation auto;
    auth-nxdomain no;
    minimal-responses yes;
    version none;
};

EOF
    mkdir -p /etc/bind/zones
    chown bind:bind /etc/bind/zones
    chmod 0755 /etc/bind/zones
    write_conf /etc/bind/dokypanel-zones.conf <<'EOF'
// DokyPanel által generált zónák – ne szerkeszd kézzel.
EOF
    write_conf /etc/bind/named.conf.local <<'EOF'
// DokyPanel: helyi zónák és a panel által kezelt zónák
include "/etc/bind/dokypanel-zones.conf";
EOF
    named-checkconf >>"$LOG_FILE" 2>&1 || die "named-checkconf hiba"
    run_quiet systemctl restart named

    # ---------- MariaDB ----------
    log "MariaDB alapkonfiguráció (InnoDB buffer pool: ${db_pool_mb} MB, RAM: ${mem_mb} MB)"
    write_conf /etc/mysql/mariadb.conf.d/60-dokypanel.cnf <<EOF
# DokyPanel MariaDB beállítások
[mysqld]
bind-address = 127.0.0.1
character-set-server = utf8mb4
collation-server = utf8mb4_unicode_ci
# RAM-arányos InnoDB buffer pool (${mem_mb} MB RAM)
innodb_buffer_pool_size = ${db_pool_mb}M
EOF
    run_quiet systemctl restart mariadb

    # ---------- Redis ----------
    log "Redis ellenőrzése (localhost only, jelszavas védelem)"
    configure_redis_auth
    run_quiet systemctl restart redis-server

    # ---------- Postfix (base) ----------
    log "Postfix alapkonfiguráció"
    postconf -e "myhostname = ${SERVER_HOSTNAME}" \
        "myorigin = ${SERVER_HOSTNAME}" \
        "mydestination = \$myhostname, localhost, localhost.localdomain" \
        "inet_interfaces = all" \
        "inet_protocols = ipv4" \
        "mynetworks =" \
        "authorized_submit_users = root" \
        "smtpd_banner = \$myhostname ESMTP" \
        "disable_vrfy_command = yes" \
        "smtpd_helo_required = yes" \
        "message_size_limit = 52428800" >>"$LOG_FILE" 2>&1
    postfix check >>"$LOG_FILE" 2>&1 || die "postfix check hiba"
    run_quiet systemctl restart postfix

    # ---------- ClamAV ----------
    apply_clamav_tuning
    if [[ -f /var/lib/clamav/main.cvd || -f /var/lib/clamav/daily.cvd ]]; then
        log "ClamAV démon engedélyezése (szignatúra-adatbázis megvan)"
        systemctl enable --now clamav-daemon >>"$LOG_FILE" 2>&1 || warn "clamav-daemon indítási probléma"
    else
        warn "ClamAV szignatúra még nincs letöltve; a clamav-daemon később indítható."
    fi

    # ---------- Egyéb szolgáltatások ----------
    run_quiet systemctl enable --now redis-server rspamd clamav-freshclam
    # A vírusadatbázist a clamav-freshclam daemon frissíti; a külön "once" timer
    # ugyanazt a naplófájlt zárolná, ezért kikapcsoljuk (hibás systemd unitot okozna).
    run_quiet systemctl disable --now clamav-freshclam-once.timer || true
    run_quiet systemctl restart rspamd
    run_quiet systemctl restart dovecot

    log "Tűzfal: FTP és DNS portok megnyitása"
    ufw allow 21/tcp >>"$LOG_FILE" 2>&1 || true
    ufw allow 40110:40210/tcp >>"$LOG_FILE" 2>&1 || true
    ufw allow 53/tcp >>"$LOG_FILE" 2>&1 || true
    ufw allow 53/udp >>"$LOG_FILE" 2>&1 || true
    ufw reload >>"$LOG_FILE" 2>&1 || true

    log "Stack telepítve."
}
