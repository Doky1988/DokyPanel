#!/usr/bin/env bash
# Stage: web – Apache vhost for the panel and its Let's Encrypt certificate.

stage_web() {
    # Az önfrissítő a web szakaszt migrációk nélkül futtatja, majd külön a
    # migrate szakaszt hívja, hogy a migrációk pontosan egyszer fussanak le.
    if [[ "${DOKYPANEL_SKIP_MIGRATIONS:-0}" != "1" ]]; then
        apply_existing_memory_tuning
    fi
    local cert_dir="/etc/letsencrypt/live/${PANEL_HOST}"
    local vhost="/etc/apache2/sites-available/dokypanel.conf"
    local cert_full="${cert_dir}/fullchain.pem" cert_key="${cert_dir}/privkey.pem"

    mkdir -p "$ACME_WEBROOT/.well-known/acme-challenge"
    chmod 0755 "$ACME_WEBROOT" "$ACME_WEBROOT/.well-known" "$ACME_WEBROOT/.well-known/acme-challenge"

    log "Apache, PHP és LLMNR biztonsági alapbeállítások"
    # A Debian security.conf-ja később töltődik be, ezért a saját nevünknek
    # betűrendben utána kell jönnie (zz-), különben felülírja a ServerTokens-t.
    write_conf /etc/apache2/conf-available/zz-dokypanel-security.conf 0644 root:root <<'EOF'
# DokyPanel – globális Apache biztonsági alapok
ServerTokens Prod
ServerSignature Off
TraceEnable Off
UseCanonicalName On

<IfModule mod_headers.c>
    Header always setifempty Strict-Transport-Security "max-age=31536000; includeSubDomains"
    Header always setifempty X-Content-Type-Options "nosniff"
    Header always setifempty Referrer-Policy "same-origin"
    Header always setifempty X-Frame-Options "SAMEORIGIN"
    Header always setifempty Permissions-Policy "camera=(), microphone=(), geolocation=()"
</IfModule>
EOF
    a2enconf zz-dokypanel-security >>"$LOG_FILE" 2>&1 || warn "Az Apache zz-dokypanel-security konfiguráció engedélyezése sikertelen"
    if [[ -e /etc/apache2/conf-available/dokypanel-security.conf || -L /etc/apache2/conf-enabled/dokypanel-security.conf ]]; then
        a2disconf dokypanel-security >>"$LOG_FILE" 2>&1 || true
    fi
    rm -f /etc/apache2/conf-enabled/dokypanel-security.conf /etc/apache2/conf-available/dokypanel-security.conf
    ensure_php_security_baseline
    harden_llmnr
    if [[ "${DOKYPANEL_SKIP_MIGRATIONS:-0}" != "1" ]]; then
        apply_existing_security_hardening
    fi

    write_http_vhost() {
        write_conf "$vhost" 0644 root:root <<EOF
# DokyPanel – HTTP (ACME kihívás és átirányítás)
<VirtualHost *:80>
    ServerName ${PANEL_HOST}
    DocumentRoot ${PANEL_DIR}/public

    Alias /.well-known/acme-challenge/ ${ACME_WEBROOT}/.well-known/acme-challenge/
    <Directory ${ACME_WEBROOT}>
        Options FollowSymLinks
        AllowOverride None
        Require all granted
    </Directory>

    <Directory ${PANEL_DIR}/public>
        Options -Indexes +FollowSymLinks
        AllowOverride None
        Require all granted
        RewriteEngine On
        RewriteCond %{REQUEST_FILENAME} !-f
        RewriteCond %{REQUEST_FILENAME} !-d
        RewriteRule ^ index.php [L]
    </Directory>

    <FilesMatch \\.php$>
        SetHandler "proxy:unix:/run/php/dokypanel.sock|fcgi://localhost"
    </FilesMatch>

    ErrorLog \${APACHE_LOG_DIR}/dokypanel.error.log
    CustomLog \${APACHE_LOG_DIR}/dokypanel.access.log combined
</VirtualHost>
EOF
    }

    write_tls_vhost() {
        write_conf "$vhost" 0644 root:root <<EOF
# DokyPanel – HTTP -> HTTPS és ACME
<VirtualHost *:80>
    ServerName ${PANEL_HOST}
    Alias /.well-known/acme-challenge/ ${ACME_WEBROOT}/.well-known/acme-challenge/
    <Directory ${ACME_WEBROOT}>
        Options FollowSymLinks
        AllowOverride None
        Require all granted
    </Directory>
    RewriteEngine On
    RewriteCond %{REQUEST_URI} !^/\\.well-known/acme-challenge/
    RewriteRule ^ https://${PANEL_HOST}%{REQUEST_URI} [R=301,L]
    ErrorLog \${APACHE_LOG_DIR}/dokypanel.error.log
    CustomLog \${APACHE_LOG_DIR}/dokypanel.access.log combined
</VirtualHost>

# DokyPanel – HTTPS
<VirtualHost *:443>
    ServerName ${PANEL_HOST}
    DocumentRoot ${PANEL_DIR}/public

    SSLEngine on
    SSLCertificateFile ${cert_full}
    SSLCertificateKeyFile ${cert_key}
    SSLProtocol -all +TLSv1.2 +TLSv1.3
    SSLCompression off
    SSLHonorCipherOrder off
    SSLUseStapling off
    SSLSessionTickets off

    <Directory ${PANEL_DIR}/public>
        Options -Indexes +FollowSymLinks
        AllowOverride None
        Require all granted
        RewriteEngine On

        # Önfrissítés alatt statikus karbantartási oldal, PHP/Laravel nélkül is működik.
        RewriteCond ${PANEL_DIR}/storage/framework/down -f
        RewriteCond %{REQUEST_URI} !^/dokypanel-maintenance\\.html$
        RewriteRule ^ - [R=503,L]

        RewriteCond %{REQUEST_FILENAME} !-f
        RewriteCond %{REQUEST_FILENAME} !-d
        RewriteRule ^ index.php [L]
    </Directory>

    ErrorDocument 503 /dokypanel-maintenance.html

    # PWA: a service worker és a manifest mindig frissen ellenőrződik a böngészőben
    <IfModule mod_headers.c>
        <Files "sw.js">
            Header set Cache-Control "no-cache, no-store, must-revalidate"
            Header set Service-Worker-Allowed "/"
        </Files>
        <Files "manifest.webmanifest">
            Header set Cache-Control "no-cache"
        </Files>
        <Files "offline.html">
            Header set Cache-Control "no-cache"
        </Files>
        <Files "dokypanel-maintenance.html">
            Header set Cache-Control "no-store"
        </Files>
    </IfModule>

    <FilesMatch \\.php$>
        SetHandler "proxy:unix:/run/php/dokypanel.sock|fcgi://localhost"
    </FilesMatch>

    Alias /phpmyadmin /usr/share/phpmyadmin
    <Directory /usr/share/phpmyadmin>
        Options -Indexes +FollowSymLinks
        AllowOverride None
        DirectoryIndex index.php
        Require all granted
        <FilesMatch \\.php$>
            SetHandler "proxy:unix:/run/php/dokypanel-pma.sock|fcgi://localhost"
        </FilesMatch>
        <Files "config.inc.php">
            Require all denied
        </Files>
        Header always set Content-Security-Policy "frame-ancestors 'self'"
    </Directory>
    # A phpMyAdmin belső könyvtárai és a webes setup ne legyenek közvetlenül elérhetők.
    <Directory /usr/share/phpmyadmin/setup>
        Require all denied
    </Directory>
    <Directory /usr/share/phpmyadmin/libraries>
        Require all denied
    </Directory>
    <Directory /usr/share/phpmyadmin/templates>
        Require all denied
    </Directory>
    <Directory /usr/share/phpmyadmin/vendor>
        Require all denied
    </Directory>

    # A CSS/JS/ikonok hosszan cache-elhetők: az URL-ben lévő ?v=filemtime
    # automatikusan új verziót ad frissítéskor. A sw.js és a manifest kivétel
    # (azokat a fenti mod_headers szabály no-cache-sel kezeli).
    <IfModule mod_headers.c>
        <LocationMatch "^/(css|js|pwa)/">
            Header set Cache-Control "public, max-age=2592000"
        </LocationMatch>
        <FilesMatch "\.(?:svg|ico|png)$">
            Header set Cache-Control "public, max-age=2592000"
        </FilesMatch>
    </IfModule>

    TraceEnable off
    ServerSignature Off

    ErrorLog \${APACHE_LOG_DIR}/dokypanel.error.log
    CustomLog \${APACHE_LOG_DIR}/dokypanel.access.log combined
</VirtualHost>
EOF
    }

    log "Apache site engedélyezése (${PANEL_HOST})"
    a2dissite 000-default >>"$LOG_FILE" 2>&1 || true

    if [[ ! -f "$cert_full" && "$SKIP_ACME" != "yes" ]]; then
        write_http_vhost
        a2ensite dokypanel >>"$LOG_FILE" 2>&1
        apache2ctl configtest >>"$LOG_FILE" 2>&1 || die "apache2ctl configtest hiba (HTTP vhost)"
        run_quiet systemctl reload apache2

        log "Let's Encrypt tanúsítvány igénylése (${PANEL_HOST})"
        local certbot_args=(certonly --webroot -w "$ACME_WEBROOT" -d "$PANEL_HOST" --cert-name "$PANEL_HOST" --non-interactive --agree-tos --keep-until-expiring)
        if [[ -n "$LETSENCRYPT_EMAIL" ]]; then
            certbot_args+=(--email "$LETSENCRYPT_EMAIL")
        else
            certbot_args+=(--register-unsafely-without-email)
        fi
        certbot "${certbot_args[@]}" >>"$LOG_FILE" 2>&1 || warn "A(z) ${PANEL_HOST} Let's Encrypt tanúsítvány igénylése sikertelen (a DNS még nem erre a szerverre mutat?). Önaláírt tanúsítvánnyal folytatjuk; a DNS beállítása után a panelen vagy a 'web' szakasz újrafuttatásával igényelhető rendes tanúsítvány."
    elif [[ ! -f "$cert_full" ]]; then
        log "Let's Encrypt igénylés kihagyva (SKIP_ACME=yes) – önaláírt tanúsítvány használata"
    else
        log "Tanúsítvány már létezik: ${cert_dir}"
    fi

    if [[ ! -f "$cert_full" || ! -f "$cert_key" ]]; then
        ensure_selfsigned_cert "$PANEL_HOST"
        cert_full="/etc/ssl/dokypanel/${PANEL_HOST}.crt"
        cert_key="/etc/ssl/dokypanel/${PANEL_HOST}.key"
        warn "A panel önaláírt tanúsítvánnyal indul (${cert_full})."
    fi

    write_tls_vhost
    a2ensite dokypanel >>"$LOG_FILE" 2>&1
    apache2ctl configtest >>"$LOG_FILE" 2>&1 || die "apache2ctl configtest hiba (TLS vhost)"

    # Reload Apache and sync the ProFTPD FTPS certificate whenever certbot renews a certificate.
    install -d -m 0755 /etc/letsencrypt/renewal-hooks/deploy
    write_conf /etc/letsencrypt/renewal-hooks/deploy/reload-apache.sh 0755 root:root <<'EOF'
#!/bin/sh
systemctl reload apache2
EOF
    write_conf /etc/letsencrypt/renewal-hooks/deploy/reload-proftpd.sh 0755 root:root <<'EOF'
#!/bin/sh
# DokyPanel – a megújult Let's Encrypt FTPS tanúsítvány telepítése a ProFTPD-hez.
set -eu

src_dir="/etc/letsencrypt/live/dokypanel-ftp"
dst_dir="/etc/proftpd/tls"
[ -s "$src_dir/fullchain.pem" ] && [ -s "$src_dir/privkey.pem" ] || exit 0
[ -f /etc/proftpd/proftpd.conf ] || exit 0

# Csak érvényes, egymáshoz tartozó cert + kulcs párost telepítünk.
openssl x509 -in "$src_dir/fullchain.pem" -noout >/dev/null 2>&1 || exit 0
openssl pkey -in "$src_dir/privkey.pem" -noout >/dev/null 2>&1 || exit 0
cert_pub="$(openssl x509 -in "$src_dir/fullchain.pem" -pubkey -noout)"
key_pub="$(openssl pkey -in "$src_dir/privkey.pem" -pubout)"
[ "$cert_pub" = "$key_pub" ] || exit 0

changed=0
if ! cmp -s "$src_dir/fullchain.pem" "$dst_dir/ftp.crt" || ! cmp -s "$src_dir/privkey.pem" "$dst_dir/ftp.key"; then
    install -d -m 0750 -o proftpd -g nogroup "$dst_dir"
    install -m 0644 -o proftpd -g nogroup "$src_dir/fullchain.pem" "$dst_dir/ftp.crt.new"
    install -m 0640 -o proftpd -g nogroup "$src_dir/privkey.pem" "$dst_dir/ftp.key.new"
    mv -f "$dst_dir/ftp.crt.new" "$dst_dir/ftp.crt"
    mv -f "$dst_dir/ftp.key.new" "$dst_dir/ftp.key"
    changed=1
fi
[ "$changed" -eq 1 ] || exit 0

if command -v proftpd >/dev/null 2>&1 && proftpd -t >/dev/null 2>&1; then
    systemctl try-restart proftpd >/dev/null 2>&1 || true
fi
exit 0
EOF

    if systemctl list-unit-files certbot.timer 2>/dev/null | grep -q '^certbot\.timer'; then
        systemctl enable --now certbot.timer >>"$LOG_FILE" 2>&1 || warn "A certbot.timer engedélyezése sikertelen – az automatikus tanúsítvány-megújítás nem fut."
    fi

    run_quiet systemctl reload apache2
    sleep 1

    # ProFTPD FTPS: külön RSA tanúsítvány a szerver hosztnévre. Nem a weboldal
    # certjét használjuk, mert az lehet ECDSA vagy más domainekre szól.
    local ftp_cert_name="dokypanel-ftp"
    local ftp_cert_dir="/etc/letsencrypt/live/${ftp_cert_name}"
    local ftp_cert_full="${ftp_cert_dir}/fullchain.pem"
    local ftp_cert_key="${ftp_cert_dir}/privkey.pem"

    if [[ ! -s "$ftp_cert_full" || ! -s "$ftp_cert_key" ]]; then
        if [[ "$SKIP_ACME" != "yes" ]]; then
            log "Let's Encrypt tanúsítvány igénylése a ProFTPD FTPS-hez (${SERVER_HOSTNAME})"
            local ftp_args=(certonly --webroot -w "$ACME_WEBROOT" -d "$SERVER_HOSTNAME" --cert-name "$ftp_cert_name" --key-type rsa --non-interactive --agree-tos --keep-until-expiring)
            if [[ -n "$LETSENCRYPT_EMAIL" ]]; then
                ftp_args+=(--email "$LETSENCRYPT_EMAIL")
            else
                ftp_args+=(--register-unsafely-without-email)
            fi
            certbot "${ftp_args[@]}" >>"$LOG_FILE" 2>&1 || warn "A(z) ${SERVER_HOSTNAME} ProFTPD FTPS tanúsítvány igénylése sikertelen (a DNS még nem erre a szerverre mutat?). A ProFTPD önaláírt tanúsítvánnyal folytatja; a 'web' szakasz újrafuttatásával újrapróbálható."
        else
            log "ProFTPD: Let's Encrypt igénylés kihagyva (SKIP_ACME=yes) – önaláírt tanúsítvány használata"
        fi
    else
        log "ProFTPD Let's Encrypt tanúsítvány már létezik: ${ftp_cert_dir}"
    fi

    if [[ -s "$ftp_cert_full" && -s "$ftp_cert_key" ]]; then
        if [[ -f /etc/proftpd/proftpd.conf ]]; then
            if /etc/letsencrypt/renewal-hooks/deploy/reload-proftpd.sh; then
                log "ProFTPD FTPS tanúsítvány beállítva (${SERVER_HOSTNAME}, automatikus megújítás)."
            else
                warn "A ProFTPD FTPS tanúsítvány telepítése sikertelen (részletek: ${LOG_FILE})."
            fi
        else
            log "ProFTPD még nincs konfigurálva – az FTPS tanúsítvány a panel szakasz után kerül telepítésre."
        fi
    else
        log "A ProFTPD önaláírt tanúsítvánnyal fut (${SERVER_HOSTNAME})."
    fi

    if curl -fsS -k --max-time 20 --resolve "${PANEL_HOST}:443:127.0.0.1" "https://${PANEL_HOST}/up" >/dev/null 2>&1; then
        log "A panel elérhető: https://${PANEL_HOST}"
    else
        warn "A panel HTTPS ellenőrzés most nem sikerült – ellenőrizd az Apache naplót (${LOG_FILE})."
    fi
}
