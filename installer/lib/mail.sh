#!/usr/bin/env bash
# Stage: mail – Postfix (virtual domains/mailboxes/aliases from the panel DB),
# Dovecot 2.4 (IMAP/POP3/LMTP, Sieve), Rspamd (DKIM, greylisting, ClamAV),
# Roundcube webmail, mail TLS certificate and firewall rules.

stage_mail() {
    apt_prepare
    ensure_dokypanel_user
    local mail_host="mail.${SERVER_HOSTNAME}"
    local cert_dir="/etc/letsencrypt/live/${mail_host}"
    local rc_dir="/opt/roundcube"
    local rc_version="1.7.7"
    local rc_sha256="cc9358a27cda7b3e62c4b6758897bc0f132fe58420d02b2e842be7e10a1dd3fb"

    log "Levelezés: vmail felhasználó és könyvtárak"
    if ! id vmail >/dev/null 2>&1; then
        useradd --system --user-group --home-dir /var/vmail --shell /usr/sbin/nologin vmail
    fi
    install -d -m 0700 -o vmail -g vmail /var/vmail
    install -d -m 0750 -o root -g dokypanel "$STATE_DIR/mail" /etc/dokypanel
    install -d -m 0750 -o root -g dovecot /etc/dovecot/sieve

    # ---------- service DB users & Roundcube database ----------
    local mail_pass="" webmail_pass="" rc_pass=""
    if [[ -f "$CONF_DIR/mail.env" ]]; then
        # shellcheck disable=SC1091
        source "$CONF_DIR/mail.env"
        mail_pass="${MAIL_DB_PASS:-}"
        webmail_pass="${WEBMAIL_DB_PASS:-}"
        rc_pass="${RC_DB_PASS:-}"
    fi
    [[ -z "$mail_pass" ]] && mail_pass="$(gen_password 32)"
    [[ -z "$webmail_pass" ]] && webmail_pass="$(gen_password 32)"
    [[ -z "$rc_pass" ]] && rc_pass="$(gen_password 32)"
    write_conf "$CONF_DIR/mail.env" 0600 root:root <<EOF
MAIL_DB_USER=dokypanel_mail
MAIL_DB_PASS=${mail_pass}
WEBMAIL_DB_USER=dokypanel_webmail
WEBMAIL_DB_PASS=${webmail_pass}
RC_DB_NAME=dokypanel_webmail
RC_DB_USER=dokypanel_rc
RC_DB_PASS=${rc_pass}
EOF

    log "Levelezés: MariaDB szolgáltatás-fiókok és Roundcube adatbázis"
    mariadb <<SQL >>"$LOG_FILE" 2>&1
CREATE USER IF NOT EXISTS 'dokypanel_mail'@'localhost' IDENTIFIED BY '${mail_pass}';
ALTER USER 'dokypanel_mail'@'localhost' IDENTIFIED BY '${mail_pass}';
GRANT SELECT ON \`dokypanel\`.\`mail_domains\` TO 'dokypanel_mail'@'localhost';
GRANT SELECT ON \`dokypanel\`.\`mail_mailboxes\` TO 'dokypanel_mail'@'localhost';
GRANT SELECT ON \`dokypanel\`.\`mail_aliases\` TO 'dokypanel_mail'@'localhost';
CREATE USER IF NOT EXISTS 'dokypanel_webmail'@'localhost' IDENTIFIED BY '${webmail_pass}';
ALTER USER 'dokypanel_webmail'@'localhost' IDENTIFIED BY '${webmail_pass}';
GRANT SELECT, UPDATE ON \`dokypanel\`.\`mail_mailboxes\` TO 'dokypanel_webmail'@'localhost';
CREATE DATABASE IF NOT EXISTS \`dokypanel_webmail\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS 'dokypanel_rc'@'localhost' IDENTIFIED BY '${rc_pass}';
ALTER USER 'dokypanel_rc'@'localhost' IDENTIFIED BY '${rc_pass}';
GRANT ALL PRIVILEGES ON \`dokypanel_webmail\`.* TO 'dokypanel_rc'@'localhost';
FLUSH PRIVILEGES;
SQL

    # ---------- Roundcube (hivatalos upstream csomag, rögzített verzió + SHA256) ----------
    if ! grep -q "define('RCUBE_VERSION', '${rc_version}')" "${rc_dir}/program/lib/Roundcube/bootstrap.php" 2>/dev/null; then
        log "Roundcube ${rc_version} letöltése és telepítése"
        local rc_tmp
        rc_tmp="$(mktemp -d)"
        curl -fsSL -o "${rc_tmp}/roundcube.tar.gz" \
            "https://github.com/roundcube/roundcubemail/releases/download/${rc_version}/roundcubemail-${rc_version}-complete.tar.gz" \
            >>"$LOG_FILE" 2>&1 || { rm -rf "$rc_tmp"; die "A Roundcube csomag letöltése sikertelen"; }
        echo "${rc_sha256}  ${rc_tmp}/roundcube.tar.gz" | sha256sum -c - >>"$LOG_FILE" 2>&1 || { rm -rf "$rc_tmp"; die "A Roundcube csomag SHA256 ellenőrzése sikertelen"; }
        rm -rf "${rc_dir}.new"
        install -d -m 0755 "${rc_dir}.new"
        tar -xzf "${rc_tmp}/roundcube.tar.gz" --strip-components=1 --no-same-owner -C "${rc_dir}.new" >>"$LOG_FILE" 2>&1 || { rm -rf "$rc_tmp" "${rc_dir}.new"; die "A Roundcube csomag kicsomagolása sikertelen"; }
        rm -rf "$rc_tmp"
        rm -rf "$rc_dir"
        mv "${rc_dir}.new" "$rc_dir"
        chown -R root:root "$rc_dir"
        find "$rc_dir" -type d -exec chmod 0755 {} +
        find "$rc_dir" -type f -exec chmod 0644 {} +
    fi

    if [[ "$(mariadb -N -B -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='dokypanel_webmail' AND table_name='users'" 2>/dev/null || echo 0)" == "0" ]]; then
        mariadb dokypanel_webmail < "${rc_dir}/SQL/mysql.initial.sql" >>"$LOG_FILE" 2>&1 || die "A Roundcube adatbázis inicializálása sikertelen"
    fi

    # ---------- Postfix maps ----------
    log "Levelezés: Postfix virtuális térképek"
    write_conf /etc/postfix/mysql-virtual-domains.cfg 0640 root:postfix <<EOF
user = dokypanel_mail
password = ${mail_pass}
hosts = 127.0.0.1
dbname = dokypanel
query = SELECT domain FROM mail_domains WHERE domain = '%s' AND active = 1
EOF
    write_conf /etc/postfix/mysql-virtual-mailboxes.cfg 0640 root:postfix <<EOF
user = dokypanel_mail
password = ${mail_pass}
hosts = 127.0.0.1
dbname = dokypanel
query = SELECT 1 FROM mail_mailboxes WHERE email = '%s' AND active = 1
EOF
    write_conf /etc/postfix/mysql-virtual-aliases.cfg 0640 root:postfix <<EOF
user = dokypanel_mail
password = ${mail_pass}
hosts = 127.0.0.1
dbname = dokypanel
query = SELECT destination FROM mail_aliases WHERE source = '%s' AND active = 1 UNION ALL SELECT email AS destination FROM mail_mailboxes WHERE email = '%s' AND active = 1 AND NOT EXISTS (SELECT 1 FROM mail_aliases WHERE source = '%s' AND active = 1)
EOF

    # ---------- Dovecot 2.4 ----------
    log "Levelezés: Dovecot 2.4 konfiguráció (virtuális postafiókok a panel adatbázisából)"
    write_conf /etc/dovecot/dovecot.conf 0640 root:dovecot <<EOF
# DokyPanel által kezelt Dovecot konfiguráció – ne szerkeszd kézzel.
dovecot_config_version = 2.4.0
dovecot_storage_version = 2.4.0

protocols = imap pop3 lmtp

mail_driver = maildir
mail_home = /var/vmail/%{user | domain}/%{user | username}
mail_path = %{home}/Maildir
mail_uid = vmail
mail_gid = vmail
mail_privileged_group = vmail

# DokyPanel: postfiók-kvóta
# A kvótát a userdb SQL-lekérdezés adja felhasználónként.
mail_plugins {
  quota = yes
}
quota_storage_size = 1G
quota "User quota" {
}

namespace inbox {
  inbox = yes
  separator = /
  mailbox Drafts {
    special_use = \\Drafts
    auto = subscribe
  }
  mailbox Junk {
    special_use = \\Junk
    auto = subscribe
  }
  mailbox Trash {
    special_use = \\Trash
    auto = subscribe
  }
  mailbox Sent {
    special_use = \\Sent
    auto = subscribe
  }
}

auth_mechanisms = plain login
auth_username_format = %{user | lower}
auth_allow_cleartext = no

ssl = yes
ssl_server_cert_file = /etc/dovecot/dokypanel-mail.crt
ssl_server_key_file = /etc/dovecot/dokypanel-mail.key
ssl_min_protocol = TLSv1.2

sql_driver = mysql
mysql 127.0.0.1 {
  user = dokypanel_mail
  password = ${mail_pass}
  dbname = dokypanel
}

passdb sql {
  query = SELECT email AS user, password_hash AS password FROM mail_mailboxes WHERE email = '%{user}' AND active = 1
}

userdb sql {
  query = SELECT CONCAT('/var/vmail/', d.domain, '/', m.local_part) AS home, CONCAT(m.quota_mb * 1024 * 1024, 'B') AS quota_storage_size FROM mail_mailboxes m JOIN mail_domains d ON d.id = m.domain_id WHERE m.email = '%{user}' AND m.active = 1
  iterate_query = SELECT email AS username FROM mail_mailboxes WHERE active = 1
}

service imap-login {
  inet_listener imap {
    port = 143
  }
  inet_listener imaps {
    port = 993
    ssl = yes
  }
}

service pop3-login {
  inet_listener pop3 {
    port = 110
  }
  inet_listener pop3s {
    port = 995
    ssl = yes
  }
}

service lmtp {
  unix_listener /var/spool/postfix/private/dovecot-lmtp {
    mode = 0600
    user = postfix
    group = postfix
  }
}

service auth {
  unix_listener /var/spool/postfix/private/auth {
    mode = 0660
    user = postfix
    group = postfix
  }
}

protocol imap {
  mail_plugins {
    quota = yes
    imap_quota = yes
  }
}

protocol pop3 {
  mail_plugins {
    quota = yes
  }
}

protocol lmtp {
  mail_plugins {
    quota = yes
    sieve = yes
  }
}

sieve_script personal {
  driver = file
  path = ~/sieve
  active_path = ~/.dovecot.sieve
  type = personal
}

sieve_script before {
  driver = file
  path = /etc/dovecot/sieve/global-before.sieve
  type = before
}
EOF

    write_conf /etc/dovecot/sieve/global-before.sieve 0644 root:root <<'EOF'
# DokyPanel: a spamek a Junk mappába kerülnek (Rspamd X-Spam-Flag fejléc)
require ["fileinto"];
if anyof (header :contains "X-Spam" "Yes", header :contains "X-Spam-Flag" "YES") {
    fileinto "Junk";
    stop;
}
EOF
    sievec /etc/dovecot/sieve/global-before.sieve >>"$LOG_FILE" 2>&1 || die "A globális Sieve szűrő fordítása sikertelen"

    # ---------- mail TLS certificate (Dovecot + Postfix + webmail vhost) ----------
    local cert_full="$cert_dir/fullchain.pem" cert_key="$cert_dir/privkey.pem"
    install -d -m 0755 "$ACME_WEBROOT/.well-known/acme-challenge"

    write_mail_http_vhost() {
        write_conf /etc/apache2/sites-available/dokypanel-mail.conf 0644 root:root <<EOF
# DokyPanel webmail – HTTP (ACME kihívás és átirányítás)
<VirtualHost *:80>
    ServerName ${mail_host}

    Alias /.well-known/acme-challenge/ ${ACME_WEBROOT}/.well-known/acme-challenge/
    <Directory ${ACME_WEBROOT}>
        Options FollowSymLinks
        AllowOverride None
        Require all granted
    </Directory>

    RewriteEngine On
    RewriteCond %{REQUEST_URI} !^/\.well-known/acme-challenge/
    RewriteRule ^ https://${mail_host}%{REQUEST_URI} [R=301,L]

    ErrorLog \${APACHE_LOG_DIR}/dokypanel-mail.error.log
    CustomLog \${APACHE_LOG_DIR}/dokypanel-mail.access.log combined
</VirtualHost>
EOF
    }

    # The mail vhost must serve the ACME webroot before a certificate can be issued.
    if [[ ! -f "$cert_full" && "$SKIP_ACME" != "yes" ]]; then
        a2ensite dokypanel-mail >>"$LOG_FILE" 2>&1 || true
        write_mail_http_vhost
        apache2ctl configtest >>"$LOG_FILE" 2>&1 || die "apache2ctl configtest hiba (mail HTTP vhost)"
        run_quiet systemctl reload apache2
        log "Levelezés: Let's Encrypt tanúsítvány igénylése (${mail_host})"
        local cb_args=(certonly --webroot -w "$ACME_WEBROOT" -d "$mail_host" --cert-name "$mail_host" --non-interactive --agree-tos --keep-until-expiring)
        if [[ -n "$LETSENCRYPT_EMAIL" ]]; then
            cb_args+=(--email "$LETSENCRYPT_EMAIL")
        else
            cb_args+=(--register-unsafely-without-email)
        fi
        certbot "${cb_args[@]}" >>"$LOG_FILE" 2>&1 || warn "A(z) ${mail_host} tanúsítvány igénylése sikertelen (van A rekord?); önaláírt tanúsítványt használunk."
    elif [[ ! -f "$cert_full" ]]; then
        log "Levelezés: Let's Encrypt igénylés kihagyva (SKIP_ACME=yes) – önaláírt tanúsítvány használata"
    fi

    # Fall back to a self-signed certificate when no Let's Encrypt certificate is available.
    if [[ ! -f "$cert_full" || ! -f "$cert_key" ]]; then
        ensure_selfsigned_cert "$mail_host"
        cert_full="/etc/ssl/dokypanel/${mail_host}.crt"
        cert_key="/etc/ssl/dokypanel/${mail_host}.key"
    fi

    # Dovecot/Postfix certificate copy (readable for both services)
    install -d -m 0750 -o root -g dovecot /etc/dovecot/certs
    install -m 0644 -o root -g root "$cert_full" /etc/dovecot/dokypanel-mail.crt
    install -m 0640 -o root -g dovecot "$cert_key" /etc/dovecot/dokypanel-mail.key
    POSTFIX_CERT="$cert_full"
    POSTFIX_KEY="$cert_key"
    chmod 0640 /etc/dovecot/dovecot.conf
    # Dovecot master reads the cert as root; Postfix smtpd runs unchrooted and reads it as root before dropping privileges.

    # ---------- Dovecot config test + start ----------
    doveconf -n >>"$LOG_FILE" 2>&1 || die "doveconf konfiguráció hiba (részletek: $LOG_FILE)"
    run_quiet systemctl restart dovecot

    # ---------- Postfix main.cf + master.cf ----------
    log "Levelezés: Postfix beállítása"
    postconf -e \
        "myhostname = ${SERVER_HOSTNAME}" \
        "myorigin = \$myhostname" \
        "mydestination = localhost, localhost.localdomain" \
        "inet_interfaces = all" \
        "inet_protocols = ipv4" \
        "mynetworks =" \
        "authorized_submit_users = root" \
        "virtual_mailbox_domains = proxy:mysql:/etc/postfix/mysql-virtual-domains.cfg" \
        "virtual_mailbox_maps = proxy:mysql:/etc/postfix/mysql-virtual-mailboxes.cfg" \
        "virtual_alias_maps = proxy:mysql:/etc/postfix/mysql-virtual-aliases.cfg" \
        "virtual_transport = lmtp:unix:private/dovecot-lmtp" \
        "smtpd_sasl_type = dovecot" \
        "smtpd_sasl_path = private/auth" \
        "smtpd_sasl_auth_enable = yes" \
        "smtpd_sasl_security_options = noanonymous" \
        "broken_sasl_auth_clients = yes" \
        "smtpd_tls_cert_file = ${POSTFIX_CERT}" \
        "smtpd_tls_key_file = ${POSTFIX_KEY}" \
        "smtpd_tls_security_level = may" \
        "smtpd_tls_auth_only = yes" \
        "smtpd_tls_protocols = >=TLSv1.2" \
        "smtpd_tls_mandatory_protocols = >=TLSv1.2" \
        "smtp_tls_security_level = may" \
        "smtp_tls_CAfile = /etc/ssl/certs/ca-certificates.crt" \
        "smtp_tls_session_cache_database = btree:\${data_directory}/smtp_scache" \
        "smtpd_relay_restrictions = permit_sasl_authenticated defer_unauth_destination" \
        "smtpd_recipient_restrictions = permit_sasl_authenticated reject_unauth_destination" \
        "smtpd_milters = inet:127.0.0.1:11332" \
        "non_smtpd_milters = inet:127.0.0.1:11332" \
        "milter_protocol = 6" \
        "milter_default_action = accept" \
        "milter_mail_macros = i {mail_addr} {client_addr} {client_name} {auth_authen}" >>"$LOG_FILE" 2>&1

    # Chroot off for smtpd (needs /etc/letsencrypt and the milter); submission/smtps services.
    sed -i -E 's/^(smtpd[[:space:]]+inet[[:space:]]+n[[:space:]]+-[[:space:]]+)y([[:space:]]+)/\1n\2/' /etc/postfix/master.cf
    sed -i -E '/^(submission|smtps)[[:space:]]/d; /^[[:space:]]+-o (syslog_name=postfix\/(submission|smtps)|smtpd_tls_wrappermode=yes|smtpd_tls_security_level=encrypt|smtpd_sasl_auth_enable=yes|smtpd_tls_auth_only=yes|smtpd_reject_unlisted_recipient=no|smtpd_relay_restrictions=permit_sasl_authenticated,reject|milter_macro_daemon_name=ORIGINATING)/d' /etc/postfix/master.cf
    cat >>/etc/postfix/master.cf <<'EOF'

# DokyPanel: hitelesített levélküldés (587 STARTTLS, 465 SMTPS)
submission inet n       -       n       -       -       smtpd
  -o syslog_name=postfix/submission
  -o smtpd_tls_security_level=encrypt
  -o smtpd_sasl_auth_enable=yes
  -o smtpd_tls_auth_only=yes
  -o smtpd_reject_unlisted_recipient=no
  -o smtpd_relay_restrictions=permit_sasl_authenticated,reject
  -o milter_macro_daemon_name=ORIGINATING
smtps     inet  n       -       n       -       -       smtpd
  -o syslog_name=postfix/smtps
  -o smtpd_tls_wrappermode=yes
  -o smtpd_tls_security_level=encrypt
  -o smtpd_sasl_auth_enable=yes
  -o smtpd_reject_unlisted_recipient=no
  -o smtpd_relay_restrictions=permit_sasl_authenticated,reject
  -o milter_macro_daemon_name=ORIGINATING
EOF
    postfix check >>"$LOG_FILE" 2>&1 || die "postfix check hiba"
    run_quiet systemctl restart postfix

    # ---------- Rspamd + ClamAV ----------
    log "Levelezés: Rspamd (greylisting, víruskeresés a ClamAV Unix socketjén)"
    install -d -m 0755 /etc/rspamd/local.d
    install -d -m 0750 -o root -g _rspamd /var/lib/rspamd/dkim
    write_conf /etc/rspamd/local.d/greylisting.conf 0644 root:root <<'EOF'
# DokyPanel: greylisting bekapcsolva
enabled = true;
EOF
    write_conf /etc/rspamd/local.d/antivirus.conf 0644 root:_rspamd <<'EOF'
# DokyPanel: ClamAV víruskeresés a Rspamd-n keresztül
clamav {
  action = "reject";
  type = "clamav";
  servers = "/var/run/clamav/clamd.ctl";
  scan_mime_parts = true;
  scan_text_mime = false;
  scan_image_mime = false;
  timeout = 10s;
}
EOF
    rspamadm configtest >>"$LOG_FILE" 2>&1 || die "rspamadm configtest hiba"
    run_quiet systemctl restart rspamd

    # ---------- Roundcube webmail ----------
    log "Levelezés: Roundcube webmail (PHP-FPM pool + vhost)"
    install -d -m 0750 -o www-data -g www-data /var/lib/roundcube/temp /var/log/roundcube
    write_conf /etc/php/${DEFAULT_PHP}/fpm/pool.d/dokypanel-webmail.conf 0644 root:root <<EOF
[dokypanel-webmail]
user = www-data
group = www-data
listen = /run/php/dokypanel-webmail.sock
listen.owner = www-data
listen.group = www-data
listen.mode = 0660

pm = dynamic
pm.max_children = 6
pm.start_servers = 1
pm.min_spare_servers = 1
pm.max_spare_servers = 2
pm.max_requests = 500

chdir = ${rc_dir}
request_terminate_timeout = 120s

php_admin_value[error_log] = /var/log/roundcube/php-error.log
php_admin_flag[log_errors] = on
php_admin_flag[display_errors] = off
php_admin_value[memory_limit] = 256M
php_admin_value[upload_max_filesize] = 25M
php_admin_value[post_max_size] = 30M
php_admin_value[max_execution_time] = 120
php_admin_value[expose_php] = Off
php_admin_value[open_basedir] = ${rc_dir}:/etc/roundcube:/var/lib/roundcube:/var/log/roundcube:/var/lib/php/sessions:/tmp:/usr/share/php
php_admin_value[session.save_path] = /var/lib/php/sessions
EOF
    "/usr/sbin/php-fpm${DEFAULT_PHP}" -t >>"$LOG_FILE" 2>&1 || die "php-fpm konfiguráció teszt sikertelen (webmail pool)"

    local rc_des=""
    if [[ -f /etc/roundcube/config.inc.php ]]; then
        rc_des="$(grep -oP "des_key'\] = '\\K[^']+" /etc/roundcube/config.inc.php 2>/dev/null || true)"
    fi
    [[ -z "$rc_des" ]] && rc_des="$(gen_secret 24)"
    write_conf /etc/roundcube/config.inc.php 0640 root:www-data <<EOF
<?php
// DokyPanel által generált Roundcube konfiguráció – ne szerkeszd kézzel.
\$config = [];

\$config['db_dsnw'] = 'mysql://dokypanel_rc:${rc_pass}@localhost/dokypanel_webmail';
// DokyPanel: Roundcube loopback a helyi Dovecot/Postfix felé (fail2ban önbannolás ellen)
\$config['imap_host'] = ['ssl://127.0.0.1:993'];
\$config['smtp_host'] = 'tls://127.0.0.1:587';
\$config['imap_conn_options'] = [
    'ssl' => [
        'verify_peer' => true,
        'verify_peer_name' => true,
        'allow_self_signed' => false,
        'peer_name' => '${mail_host}',
    ],
];
\$config['smtp_conn_options'] = [
    'ssl' => [
        'verify_peer' => true,
        'verify_peer_name' => true,
        'allow_self_signed' => false,
        'peer_name' => '${mail_host}',
    ],
];
\$config['smtp_user'] = '%u';
\$config['smtp_pass'] = '%p';
\$config['support_url'] = '';
\$config['product_name'] = 'DokyPanel Webmail';
\$config['temp_dir'] = '/var/lib/roundcube/temp';
\$config['log_driver'] = 'file';
\$config['log_logins'] = true;
\$config['log_dir'] = '/var/log/roundcube';
\$config['des_key'] = '${rc_des}';
\$config['plugins'] = ['archive', 'markasjunk', 'password'];
\$config['skin'] = 'elastic';
\$config['enable_spellcheck'] = false;
\$config['login_autocomplete'] = 2;
\$config['session_lifetime'] = 30;
\$config['force_https'] = true;
\$config['use_https'] = true;
\$config['username_domain'] = '';
\$config['mail_pagesize'] = 50;
\$config['addressbook_pagesize'] = 50;
EOF
    install -d -m 0750 -o root -g www-data /etc/roundcube/plugins/password
    write_conf /etc/roundcube/plugins/password/config.inc.php 0640 root:www-data <<EOF
<?php
// DokyPanel: jelszócsere a panel mail_mailboxes táblájában (SHA512-CRYPT)
\$config['password_driver'] = 'sql';
\$config['password_db_dsn'] = 'mysql://dokypanel_webmail:${webmail_pass}@localhost/dokypanel';
\$config['password_query'] = 'UPDATE mail_mailboxes SET password_hash = %P WHERE email = %u AND active = 1';
\$config['password_algorithm'] = 'sha512-crypt';
\$config['password_algorithm_prefix'] = '{SHA512-CRYPT}';
\$config['password_minimum_length'] = 8;
\$config['password_confirm_current'] = true;
\$config['password_module'] = 'password';
EOF
    # Roundcube expects the "password_hash" column; the password plugin hashes with password_algorithm.
    # (The SQL driver substitutes %P with the hashed value.)

    # A konfigurációk a /etc/roundcube alatt maradnak (a telepítő oda generálja őket),
    # az upstream Roundcube pedig a saját config/plugins mappájából szimbolikus linkkel éri el.
    ln -sfn /etc/roundcube/config.inc.php "${rc_dir}/config/config.inc.php"
    ln -sfn /etc/roundcube/plugins/password/config.inc.php "${rc_dir}/plugins/password/config.inc.php"

    write_mail_tls_vhost() {
        write_conf /etc/apache2/sites-available/dokypanel-mail.conf 0644 root:root <<EOF
# DokyPanel webmail – HTTP -> HTTPS és ACME
<VirtualHost *:80>
    ServerName ${mail_host}
    Alias /.well-known/acme-challenge/ ${ACME_WEBROOT}/.well-known/acme-challenge/
    <Directory ${ACME_WEBROOT}>
        Options FollowSymLinks
        AllowOverride None
        Require all granted
    </Directory>
    RewriteEngine On
    RewriteCond %{REQUEST_URI} !^/\.well-known/acme-challenge/
    RewriteRule ^ https://${mail_host}%{REQUEST_URI} [R=301,L]
    ErrorLog \${APACHE_LOG_DIR}/dokypanel-mail.error.log
    CustomLog \${APACHE_LOG_DIR}/dokypanel-mail.access.log combined
</VirtualHost>

# DokyPanel webmail – HTTPS (Roundcube)
<VirtualHost *:443>
    ServerName ${mail_host}

    SSLEngine on
    SSLCertificateFile ${cert_full}
    SSLCertificateKeyFile ${cert_key}
    SSLProtocol -all +TLSv1.2 +TLSv1.3
    SSLCompression off
    SSLHonorCipherOrder off
    SSLUseStapling off
    SSLSessionTickets off

    Alias /webmail ${rc_dir}/public_html
    RedirectMatch ^/\$ /webmail/

    <Directory ${rc_dir}/public_html>
        Options -Indexes +FollowSymLinks
        AllowOverride None
        DirectoryIndex index.php
        Require all granted
        Header always set Content-Security-Policy "frame-ancestors 'self'"
    </Directory>

    <FilesMatch \\.php$>
        SetHandler "proxy:unix:/run/php/dokypanel-webmail.sock|fcgi://localhost"
    </FilesMatch>

    TraceEnable off
    ServerSignature Off

    ErrorLog \${APACHE_LOG_DIR}/dokypanel-mail.error.log
    CustomLog \${APACHE_LOG_DIR}/dokypanel-mail.access.log combined
</VirtualHost>
EOF
    }
    write_mail_tls_vhost
    a2ensite dokypanel-mail >>"$LOG_FILE" 2>&1 || true
    apache2ctl configtest >>"$LOG_FILE" 2>&1 || die "apache2ctl configtest hiba (mail vhost)"
    run_quiet systemctl reload "php${DEFAULT_PHP}-fpm"
    run_quiet systemctl reload apache2

    apply_postfix_local_hardening
    apply_clamav_socket_hardening
    apply_rspamd_hardening
    apply_roundcube_hardening

    # ---------- fail2ban + firewall ----------
    log "Levelezés: fail2ban és tűzfal"
    write_conf /etc/fail2ban/jail.d/dokypanel-mail.conf 0644 root:root <<'EOF'
[postfix]
enabled = true
mode = extra

[postfix-sasl]
enabled = true

[dovecot]
enabled = true
EOF
    run_quiet systemctl restart fail2ban

    for rule in 25/tcp 465/tcp 587/tcp 993/tcp 995/tcp 110/tcp 143/tcp; do
        ufw allow "$rule" >>"$LOG_FILE" 2>&1 || true
    done
    ufw reload >>"$LOG_FILE" 2>&1 || true

    log "Levelezés: kész. Webmail: https://${mail_host}/"
}
