#!/usr/bin/env bash
# Stage: base – base OS preparation and hardening.

stage_base() {
    apt_prepare

    log "Alapcsomagok telepítése"
    apt_install -q ca-certificates curl gnupg git unzip zip jq rsync dnsutils acl cron locales tzdata \
        bzip2 xz-utils tar gzip nano vim-tiny htop tmux tree procps ufw fail2ban unattended-upgrades apt-listchanges \
        openssl sudo

    log "Időzóna beállítása: $TIMEZONE"
    ln -sf "/usr/share/zoneinfo/$TIMEZONE" /etc/localtime
    echo "$TIMEZONE" >/etc/timezone

    if [[ "${SWAP_SIZE_MB}" -gt 0 && ! -f /swapfile ]] && ! swapon --show | grep -q .; then
        log "Swap fájl létrehozása (${SWAP_SIZE_MB} MB)"
        fallocate -l "${SWAP_SIZE_MB}M" /swapfile || dd if=/dev/zero of=/swapfile bs=1M count="$SWAP_SIZE_MB" status=none
        chmod 600 /swapfile
        mkswap /swapfile >>"$LOG_FILE" 2>&1
        swapon /swapfile
        grep -q '^/swapfile ' /etc/fstab || echo '/swapfile none swap sw 0 0' >>/etc/fstab
    fi

    log "Kernel paraméterek (sysctl)"
    write_conf /etc/sysctl.d/90-dokypanel.conf <<'EOF'
# DokyPanel alap biztonsági beállítások
net.ipv4.tcp_syncookies = 1
net.ipv4.conf.all.rp_filter = 1
net.ipv4.conf.default.rp_filter = 1
net.ipv4.conf.all.accept_redirects = 0
net.ipv4.conf.default.accept_redirects = 0
net.ipv4.conf.all.send_redirects = 0
net.ipv4.conf.all.accept_source_route = 0
net.ipv4.conf.default.accept_source_route = 0
net.ipv6.conf.all.accept_redirects = 0
net.ipv6.conf.default.accept_redirects = 0
net.ipv4.icmp_echo_ignore_broadcasts = 1
kernel.kptr_restrict = 1
kernel.dmesg_restrict = 1
kernel.yama.ptrace_scope = 1
fs.protected_hardlinks = 1
fs.protected_symlinks = 1
EOF
    sysctl --system >>"$LOG_FILE" 2>&1 || warn "sysctl --system részben sikertelen"

    log "Automatikus biztonsági frissítések"
    write_conf /etc/apt/apt.conf.d/20auto-upgrades <<'EOF'
APT::Periodic::Update-Package-Lists "1";
APT::Periodic::Unattended-Upgrade "1";
APT::Periodic::AutocleanInterval "7";
EOF
    # A Sury PHP repó is tartozzon az automatikusan frissülő források közé, és a rendszer
    # SOHA ne induljon újra magától (reboot csak kézi művelet a panelről).
    write_conf /etc/apt/apt.conf.d/52dokypanel-unattended-upgrades <<'EOF'
// DokyPanel – automatikus frissítések: Debian + Sury PHP + Rspamd. Automatikus újraindítás SOHA.
Unattended-Upgrade::Origins-Pattern {
    "origin=Debian,codename=${distro_codename},label=Debian";
    "origin=Debian,codename=${distro_codename},label=Debian-Security";
    "origin=Debian,codename=${distro_codename}-security,label=Debian-Security";
    "origin=deb.sury.org,codename=${distro_codename}";
    "origin=Rspamd,codename=${distro_codename}";
};
Unattended-Upgrade::Automatic-Reboot "false";
Unattended-Upgrade::Automatic-Reboot-WithUsers "false";
Unattended-Upgrade::Remove-Unused-Dependencies "false";
Unattended-Upgrade::Remove-Unused-Kernel-Packages "true";
EOF
    run_quiet systemctl enable --now unattended-upgrades

    log "fail2ban engedélyezése"
    write_conf /etc/fail2ban/jail.d/dokypanel.conf <<'EOF'
[DEFAULT]
banaction = iptables-multiport
banaction_allports = iptables-allports
backend = systemd

[sshd]
enabled = true
maxretry = 5
findtime = 10m
bantime = 1h
EOF
    run_quiet systemctl enable --now fail2ban
    run_quiet systemctl restart fail2ban

    # Hibás soros konzol (VPS-eken gyakori): ha a serial-getty@ttyS0 folyamatosan
    # újraindul ("failed to get terminal attributes"), maszkoljuk, hogy ne szemetelje
    # a journalt. Valódi, működő soros konzol esetén nem nyúlunk hozzá.
    if journalctl -u serial-getty@ttyS0.service --since '10 minutes ago' --no-pager 2>/dev/null | grep -q 'failed to get terminal attributes'; then
        log "Hibás soros konzol (serial-getty@ttyS0) maszkolása"
        run_quiet systemctl stop serial-getty@ttyS0.service || true
        run_quiet systemctl mask serial-getty@ttyS0.service || true
    fi

    log "Tűzfal (ufw) alapbeállítása"
    ufw default deny incoming >>"$LOG_FILE" 2>&1
    ufw default allow outgoing >>"$LOG_FILE" 2>&1
    ufw allow 22/tcp >>"$LOG_FILE" 2>&1
    ufw allow 80/tcp >>"$LOG_FILE" 2>&1
    ufw allow 443/tcp >>"$LOG_FILE" 2>&1
    ufw --force enable >>"$LOG_FILE" 2>&1

    log "DokyPanel rendszerfelhasználó és könyvtárak"
    ensure_dokypanel_user
    install -d -m 0750 -o root -g dokypanel "$CONF_DIR" "$STATE_DIR" "$LOG_DIR" /run/dokypanel /opt/dokypanel
    mkdir -p "$LOG_DIR/installer"

    write_conf /etc/tmpfiles.d/dokypanel.conf <<'EOF'
d /run/dokypanel 0750 root dokypanel -
EOF
    systemd-tmpfiles --create /etc/tmpfiles.d/dokypanel.conf >>"$LOG_FILE" 2>&1 || true

    log "Biztonsági mentés: könyvtár és napi timer (02:00)"
    install -d -m 0700 -o root -g root /var/backups/dokypanel
    write_conf /etc/systemd/system/dokypanel-backup.service 0644 root:root <<'EOF'
[Unit]
Description=DokyPanel daily backup
After=network-online.target mariadb.service
Wants=network-online.target

[Service]
Type=oneshot
ExecStart=/opt/dokypanel/agent/dokypanel-agent --backup
Nice=10
IOSchedulingClass=best-effort
IOSchedulingPriority=6
EOF
    write_conf /etc/systemd/system/dokypanel-backup.timer 0644 root:root <<'EOF'
[Unit]
Description=DokyPanel daily backup timer

[Timer]
OnCalendar=*-*-* 02:00:00
RandomizedDelaySec=600
Persistent=true

[Install]
WantedBy=timers.target
EOF
    systemctl daemon-reload >>"$LOG_FILE" 2>&1 || true
    run_quiet systemctl enable --now dokypanel-backup.timer
}
