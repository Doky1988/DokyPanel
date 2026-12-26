#!/usr/bin/env bash
# Stage: web – Apache vhost for the panel and its Let's Encrypt certificate.

stage_web() {
    local cert_dir="/etc/letsencrypt/live/${PANEL_HOST}"
    local vhost="/etc/apache2/sites-available/dokypanel.conf"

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
    SSLCertificateFile ${cert_dir}/fullchain.pem
    SSLCertificateKeyFile ${cert_dir}/privkey.pem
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

    Alias /phpmyadmin /usr/share/phpmyadmin
    <Directory /usr/share/phpmyadmin>
        Options -Indexes +FollowSymLinks
        AllowOverride None
        DirectoryIndex index.php
        Require all granted
    </Directory>

    <FilesMatch \\.php$>
        SetHandler "proxy:unix:/run/php/dokypanel.sock|fcgi://localhost"
    </FilesMatch>

    TraceEnable off
    ServerSignature Off

    ErrorLog \${APACHE_LOG_DIR}/dokypanel.error.log
    CustomLog \${APACHE_LOG_DIR}/dokypanel.access.log combined
</VirtualHost>
EOF
    }

    log "Apache site engedélyezése (${PANEL_HOST})"
    a2dissite 000-default >>"$LOG_FILE" 2>&1 || true

    if [[ ! -f "${cert_dir}/fullchain.pem" ]]; then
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
        certbot "${certbot_args[@]}" >>"$LOG_FILE" 2>&1 || die "certbot sikertelen (részletek: $LOG_FILE)"
    else
        log "Tanúsítvány már létezik: ${cert_dir}"
    fi

    write_tls_vhost
    a2ensite dokypanel >>"$LOG_FILE" 2>&1
    apache2ctl configtest >>"$LOG_FILE" 2>&1 || die "apache2ctl configtest hiba (TLS vhost)"

    # Reload Apache whenever certbot renews a certificate.
    write_conf /etc/letsencrypt/renewal-hooks/deploy/reload-apache.sh 0755 root:root <<'EOF'
#!/bin/sh
systemctl reload apache2
EOF

    run_quiet systemctl reload apache2
    sleep 1

    if curl -fsS --max-time 20 "https://${PANEL_HOST}/up" >/dev/null 2>&1; then
        log "A panel elérhető: https://${PANEL_HOST}"
    else
        warn "A panel HTTPS ellenőrzés most nem sikerült – ellenőrizd a DNS-t és az Apache naplót."
    fi
}
