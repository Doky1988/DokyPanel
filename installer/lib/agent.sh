#!/usr/bin/env bash
# Stage: agent – build and install the DokyPanel agent.

stage_agent() {
    ensure_dokypanel_user
    install -d -m 0755 -o root -g root "$AGENT_DIR"
    install -d -m 0750 -o root -g dokypanel "$CONF_DIR" "$STATE_DIR" /run/dokypanel
    install -d -m 0750 -o dokypanel -g dokypanel "$LOG_DIR"
    if [[ ! -s "$STATE_DIR/installed-at" ]]; then
        write_conf "$STATE_DIR/installed-at" 0644 root:root <<<"$(date -Iseconds)"
    fi

    if ! command -v go >/dev/null 2>&1; then
        log "Go telepítése"
        apt_prepare
        apt_install -q golang-go
    fi

    log "Agent fordítása"
    (
        cd "$REPO_DIR/agent"
        CGO_ENABLED=0 go build -trimpath -ldflags="-s -w" -o "$AGENT_DIR/dokypanel-agent" .
    ) >>"$LOG_FILE" 2>&1 || die "Az agent fordítása sikertelen"

    chown root:root "$AGENT_DIR/dokypanel-agent"
    chmod 0755 "$AGENT_DIR/dokypanel-agent"

    if [[ ! -s "$CONF_DIR/agent.token" ]]; then
        log "Agent token generálása"
        gen_secret 64 >"$CONF_DIR/agent.token"
    fi
    chown root:dokypanel "$CONF_DIR/agent.token"
    chmod 0640 "$CONF_DIR/agent.token"

    log "Systemd unit telepítése"
    write_conf /etc/systemd/system/dokypanel-agent.service <<EOF
[Unit]
Description=DokyPanel Agent
Documentation=https://github.com/dokypanel
After=network-online.target local-fs.target
Wants=network-online.target

[Service]
Type=simple
ExecStart=${AGENT_DIR}/dokypanel-agent --socket /run/dokypanel/agent.sock --token-file ${CONF_DIR}/agent.token
Restart=on-failure
RestartSec=2
NoNewPrivileges=false
PrivateTmp=true
ProtectHome=true
ProtectKernelTunables=true
ProtectKernelModules=true
ProtectControlGroups=true
ProtectClock=true
RestrictSUIDSGID=true
LockPersonality=true
LimitNOFILE=65536

[Install]
WantedBy=multi-user.target
EOF
    # Automatikus karbantartás (mentés, frissítések, phpMyAdmin, ellenőrzés, e-mail).
    # Az időpontot a panel írja felül a timer drop-injében; a rendszer SOHA nem indul újra magától.
    write_conf /etc/systemd/system/dokypanel-maintenance.service <<EOF
[Unit]
Description=DokyPanel automatic maintenance (backup, updates, health check, e-mail)
After=network-online.target mariadb.service
Wants=network-online.target

[Service]
Type=oneshot
ExecStart=${AGENT_DIR}/dokypanel-agent --maintenance
Nice=10
IOSchedulingClass=best-effort
IOSchedulingPriority=6
EOF
    write_conf /etc/systemd/system/dokypanel-maintenance.timer <<EOF
[Unit]
Description=DokyPanel automatic maintenance timer

[Timer]
OnCalendar=*-*-* 03:30:00
RandomizedDelaySec=300
Persistent=true
Unit=dokypanel-maintenance.service

[Install]
WantedBy=timers.target
EOF
    systemctl daemon-reload >>"$LOG_FILE" 2>&1
    run_quiet systemctl enable dokypanel-agent
    run_quiet systemctl restart dokypanel-agent
    run_quiet systemctl enable --now dokypanel-maintenance.timer

    for _ in $(seq 1 20); do
        [[ -S /run/dokypanel/agent.sock ]] && break
        sleep 0.25
    done
    if curl -fsS --unix-socket /run/dokypanel/agent.sock -H "Authorization: Bearer $(cat "$CONF_DIR/agent.token")" http://localhost/v1/health 2>/dev/null | grep -q '"ok":true'; then
        log "Agent fut, egészségügyi ellenőrzés rendben."
    else
        die "Az agent nem válaszol a Unix socketon"
    fi
}
