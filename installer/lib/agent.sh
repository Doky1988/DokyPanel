#!/usr/bin/env bash
# Stage: agent – build and install the DokyPanel agent.

GO_TOOLCHAIN_VERSION="1.27.5"
GO_TOOLCHAIN_SHA256_AMD64="174b28eaedab04ef98bf14ee72d24122d14f66fcde618c76028b61d9f88fff91"
GO_TOOLCHAIN_SHA256_ARM64="6646f0fca41f88090aef3ebbfc2b93a80b33c329f16f8a140302809eea0ebbdb"
GO_TOOLCHAIN_DIR="/usr/local/go"
GO_TOOLCHAIN_BIN="${GO_TOOLCHAIN_DIR}/bin/go"

go_toolchain_arch() {
    case "$(uname -m)" in
        x86_64|amd64) echo "amd64" ;;
        aarch64|arm64) echo "arm64" ;;
        *) return 1 ;;
    esac
}

go_toolchain_version() {
    if [[ -x "$GO_TOOLCHAIN_BIN" ]]; then
        "$GO_TOOLCHAIN_BIN" env GOVERSION 2>/dev/null | sed 's/^go//'
    fi
}

go_version_at_least() {
    local have="$1" need="$2"
    [[ -n "$have" ]] || return 1
    [[ "$(printf '%s\n%s\n' "$need" "$have" | sort -V | head -n 1)" == "$need" ]]
}

ensure_go_toolchain() {
    local arch have sha url tmpdir
    arch="$(go_toolchain_arch)" || die "A Go toolchain ehhez az architektúrához nem támogatott: $(uname -m)"
    have="$(go_toolchain_version)"
    if go_version_at_least "$have" "$GO_TOOLCHAIN_VERSION"; then
        install -d -m 0755 /usr/local/bin
        ln -sfn "$GO_TOOLCHAIN_BIN" /usr/local/bin/go
        ln -sfn "${GO_TOOLCHAIN_DIR}/bin/gofmt" /usr/local/bin/gofmt
        log "Go toolchain már megfelelő: go${have} (szükséges: ${GO_TOOLCHAIN_VERSION})"
        return 0
    fi

    case "$arch" in
        amd64) sha="$GO_TOOLCHAIN_SHA256_AMD64" ;;
        arm64) sha="$GO_TOOLCHAIN_SHA256_ARM64" ;;
    esac
    url="https://go.dev/dl/go${GO_TOOLCHAIN_VERSION}.linux-${arch}.tar.gz"
    log "Hivatalos Go ${GO_TOOLCHAIN_VERSION} telepítése (${arch})"
    tmpdir="$(mktemp -d /tmp/dokypanel-go.XXXXXX)" || die "A Go letöltési könyvtára nem hozható létre"
    if ! curl -fsSL --max-time 300 -o "$tmpdir/go.tar.gz" "$url" >>"$LOG_FILE" 2>&1; then
        rm -rf "$tmpdir"
        die "A Go ${GO_TOOLCHAIN_VERSION} letöltése sikertelen"
    fi
    if ! (cd "$tmpdir" && printf '%s  go.tar.gz\n' "$sha" | sha256sum -c - >>"$LOG_FILE" 2>&1); then
        rm -rf "$tmpdir"
        die "A Go ${GO_TOOLCHAIN_VERSION} csomag SHA256 ellenőrzése sikertelen"
    fi
    rm -rf "$GO_TOOLCHAIN_DIR"
    if ! tar -C /usr/local -xzf "$tmpdir/go.tar.gz" >>"$LOG_FILE" 2>&1; then
        rm -rf "$tmpdir"
        die "A Go ${GO_TOOLCHAIN_VERSION} kicsomagolása sikertelen"
    fi
    rm -rf "$tmpdir"
    install -d -m 0755 "$GO_TOOLCHAIN_DIR" /usr/local/bin
    chown -R root:root "$GO_TOOLCHAIN_DIR"
    ln -sfn "$GO_TOOLCHAIN_BIN" /usr/local/bin/go
    ln -sfn "${GO_TOOLCHAIN_DIR}/bin/gofmt" /usr/local/bin/gofmt
    have="$(go_toolchain_version)"
    if ! go_version_at_least "$have" "$GO_TOOLCHAIN_VERSION"; then
        die "A Go toolchain telepítése után a verzió nem megfelelő: ${have:-ismeretlen}"
    fi
    log "Go toolchain kész: go${have}"
}

stage_agent() {
    ensure_dokypanel_user
    install -d -m 0755 -o root -g root "$AGENT_DIR"
    install -d -m 0750 -o root -g dokypanel "$CONF_DIR" "$STATE_DIR" /run/dokypanel
    install -d -m 0750 -o dokypanel -g dokypanel "$LOG_DIR"
    if [[ ! -s "$STATE_DIR/installed-at" ]]; then
        write_conf "$STATE_DIR/installed-at" 0644 root:root <<<"$(date -Iseconds)"
    fi

    ensure_go_toolchain

    log "Agent fordítása"
    (
        cd "$REPO_DIR/agent"
        CGO_ENABLED=0 "$GO_TOOLCHAIN_BIN" build -trimpath -ldflags="-s -w" -o "$AGENT_DIR/dokypanel-agent" .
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
# A ProtectKernelModules a /usr/lib/modules-t (és a /lib/modules symlinket)
# read-only-ra mountolná, ezért a panelről indított kernelcsomag-frissítés
# nem tudná telepíteni az új modulokat. Ezért itt tudatosan nincs bekapcsolva.
ProtectControlGroups=true
ProtectClock=true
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
    # A tokent nem tesszük a curl parancssorába (processzlista), hanem stdinről
    # olvasott curl-konfigurációban adjuk át.
    if printf 'header = "Authorization: Bearer %s"\nurl = "http://localhost/v1/health"\n' "$(cat "$CONF_DIR/agent.token")" \
        | curl -fsS --config - --unix-socket /run/dokypanel/agent.sock 2>/dev/null | grep -q '"ok":true'; then
        log "Agent fut, egészségügyi ellenőrzés rendben."
    else
        die "Az agent nem válaszol a Unix socketon"
    fi
}
