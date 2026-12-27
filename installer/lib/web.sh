#!/usr/bin/env bash
# Stage: web – Apache vhost for the panel and its Let's Encrypt certificate.

stage_web() {
    local cert_dir="/etc/letsencrypt/live/${PANEL_HOST}"
    local vhost="/etc/apache2/sites-available/dokypanel.conf"
    local cert_full="${cert_dir}/fullchain.pem" cert_key="${cert_dir}/privkey.pem"

    mkdir -p "$ACME_WEBROOT/.well-known/acme-challenge"
    chmod 0755 "$ACME_WEBROOT" "$ACME_WEBROOT/.well-known" "$ACME_WEBROOT/.well-known/acme-challenge"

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
    RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [R=301,L]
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
        RewriteCond %{REQUEST_FILENAME} !-f
        RewriteCond %{REQUEST_FILENAME} !-d
        RewriteRule ^ index.php [L]
    </Directory>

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

    # Reload Apache whenever certbot renews a certificate.
    install -d -m 0755 /etc/letsencrypt/renewal-hooks/deploy
    write_conf /etc/letsencrypt/renewal-hooks/deploy/reload-apache.sh 0755 root:root <<'EOF'
#!/bin/sh
systemctl reload apache2
EOF

    run_quiet systemctl reload apache2
    sleep 1

    if curl -fsS -k --max-time 20 --resolve "${PANEL_HOST}:443:127.0.0.1" "https://${PANEL_HOST}/up" >/dev/null 2>&1; then
        log "A panel elérhető: https://${PANEL_HOST}"
    else
        warn "A panel HTTPS ellenőrzés most nem sikerült – ellenőrizd az Apache naplót (${LOG_FILE})."
    fi
}
