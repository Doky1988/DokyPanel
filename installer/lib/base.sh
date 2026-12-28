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

    local mem_mb swap_mb free_mb total_mb reserve_mb safe_mb swap_ok=1
    mem_mb="$(system_total_mem_mb)"
    if [[ "${SWAP_SIZE_MB}" == "auto" ]]; then
        swap_mb="$(swap_target_mb "$mem_mb")"
        log "Swap méret automatikusan: ${swap_mb} MB (RAM: ${mem_mb} MB)"
    elif [[ "${SWAP_SIZE_MB}" =~ ^[0-9]+$ ]]; then
        swap_mb="${SWAP_SIZE_MB}"
    else
        swap_mb="$(swap_target_mb "$mem_mb")"
        warn "Érvénytelen SWAP_SIZE_MB érték (${SWAP_SIZE_MB}); automatikus méret: ${swap_mb} MB"
    fi

    if (( swap_mb == 0 )); then
        log "Swap létrehozása kikapcsolva (SWAP_SIZE_MB=0)"
    elif [[ -f /swapfile ]]; then
        log "A /swapfile már létezik, nem módosítom"
    elif swapon --show 2>/dev/null | grep -q .; then
        log "Már van aktív swap a rendszeren, nem hozok létre újat"
    else
        free_mb="$(df -Pm / | awk 'NR==2 {print $4}')"
        total_mb="$(df -Pm / | awk 'NR==2 {print $2}')"
        if ! [[ "$free_mb" =~ ^[0-9]+$ && "$total_mb" =~ ^[0-9]+$ ]]; then
            free_mb=0
            total_mb=0
        fi
        reserve_mb=$(( total_mb / 10 ))
        (( reserve_mb < 10240 )) && reserve_mb=10240
        if (( swap_mb + reserve_mb > free_mb )); then
            safe_mb=$(( free_mb - reserve_mb ))
            (( safe_mb < 0 )) && safe_mb=0
            safe_mb=$(( safe_mb / 256 * 256 ))
            if (( safe_mb < 512 )); then
                warn "Nincs elég szabad hely a swap létrehozásához (szabad: ${free_mb} MB, tartalék: ${reserve_mb} MB) – swap kihagyva."
                swap_mb=0
            else
                warn "Kevés a szabad hely a tervezett ${swap_mb} MB swaphöz; csökkentve ${safe_mb} MB-ra (szabad: ${free_mb} MB, tartalék: ${reserve_mb} MB)."
                swap_mb="$safe_mb"
            fi
        fi
        if (( swap_mb > 0 )); then
            log "Swap fájl létrehozása (${swap_mb} MB)"
            if ! fallocate -l "${swap_mb}M" /swapfile >>"$LOG_FILE" 2>&1; then
                rm -f /swapfile
                if ! dd if=/dev/zero of=/swapfile bs=1M count="$swap_mb" status=none >>"$LOG_FILE" 2>&1; then
                    swap_ok=0
                fi
            fi
            if (( swap_ok == 1 )); then
                chmod 600 /swapfile >>"$LOG_FILE" 2>&1 || swap_ok=0
            fi
            if (( swap_ok == 1 )); then
                mkswap /swapfile >>"$LOG_FILE" 2>&1 || swap_ok=0
            fi
            if (( swap_ok == 1 )); then
                swapon /swapfile >>"$LOG_FILE" 2>&1 || swap_ok=0
            fi
            if (( swap_ok == 1 )); then
                grep -q '^/swapfile ' /etc/fstab || echo '/swapfile none swap sw 0 0' >>/etc/fstab
                log "Swap aktív: ${swap_mb} MB"
            else
                rm -f /swapfile
                warn "A swap fájl létrehozása vagy aktiválása sikertelen (${swap_mb} MB) – a telepítés swap nélkül folytatódik."
            fi
        fi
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
    write_conf /etc/sysctl.d/91-dokypanel-tuning.conf <<'EOF'
# DokyPanel – webes szerver kernel tuning
net.core.somaxconn = 4096
net.core.netdev_max_backlog = 16384
net.ipv4.tcp_max_syn_backlog = 4096
net.ipv4.tcp_fin_timeout = 15
net.ipv4.tcp_keepalive_time = 300
net.ipv4.tcp_keepalive_intvl = 30
net.ipv4.tcp_keepalive_probes = 5
net.ipv4.tcp_tw_reuse = 1
net.ipv4.ip_local_port_range = 10240 65000
net.ipv4.tcp_slow_start_after_idle = 0

vm.swappiness = 10
vm.vfs_cache_pressure = 50
vm.dirty_background_ratio = 5
vm.dirty_ratio = 10

fs.file-max = 200000
fs.inotify.max_user_watches = 524288
EOF
    if command -v modprobe >/dev/null 2>&1 && modprobe tcp_bbr >/dev/null 2>&1; then
        write_conf /etc/modules-load.d/dokypanel-bbr.conf <<'EOF'
tcp_bbr
EOF
        cat >> /etc/sysctl.d/91-dokypanel-tuning.conf <<'EOF'

# BBR congestion control (csak ha a kernel támogatja)
net.core.default_qdisc = fq
net.ipv4.tcp_congestion_control = bbr
EOF
        log "BBR congestion control engedélyezve"
    else
        log "A tcp_bbr modul nem érhető el, BBR kihagyva"
    fi
    sysctl --system >>"$LOG_FILE" 2>&1 || warn "sysctl --system részben sikertelen"

    log "LLMNR kikapcsolása"
    harden_llmnr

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

    log "fail2ban engedélyezése és hardening"
    configure_fail2ban_hardening
    run_quiet systemctl enable --now fail2ban
    run_quiet systemctl restart fail2ban

    # Hibás soros konzol (VPS-eken gyakori): ha a serial-getty@ttyS0 folyamatosan
    # újraindul ("failed to get terminal attributes"), maszkoljuk, hogy ne szemetelje
    # a journalt. Valódi, működő soros konzol esetén nem nyúlunk hozzá.
    apply_serial_getty_fix

    log "Tűzfal (ufw) alapbeállítása"
    local ssh_ports=() ssh_port
    if command -v sshd >/dev/null 2>&1; then
        while IFS= read -r ssh_port; do
            if [[ "$ssh_port" =~ ^[0-9]+$ ]] && (( ssh_port >= 1 && ssh_port <= 65535 )); then
                ssh_ports+=("$ssh_port")
            fi
        done < <(sshd -T 2>/dev/null | awk '$1 == "port" { print $2 }' | sort -un)
    fi
    if (( ${#ssh_ports[@]} == 0 )); then
        ssh_ports=(22)
    fi
    ufw default deny incoming >>"$LOG_FILE" 2>&1
    ufw default allow outgoing >>"$LOG_FILE" 2>&1
    for ssh_port in "${ssh_ports[@]}"; do
        ufw allow "${ssh_port}/tcp" >>"$LOG_FILE" 2>&1 || warn "Az SSH port (${ssh_port}) UFW engedélyezése sikertelen"
    done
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
