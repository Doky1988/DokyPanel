#!/usr/bin/env bash
# Common helpers for the DokyPanel installer.

LOG_FILE="${LOG_FILE:-/var/log/dokypanel/install.log}"

# Colors are used only on an interactive terminal (NO_COLOR / --no-color respected).
# Truecolor terminals get the exact DokyPanel brand palette; others fall back to 256 colors.
if [[ -t 1 && -z "${NO_COLOR:-}" && "${DOKYPANEL_NO_COLOR:-0}" != "1" ]]; then
    C_RESET=$'\033[0m'
    C_BOLD=$'\033[1m'
    C_DIM=$'\033[2m'
    if [[ "${COLORTERM:-}" == "truecolor" || "${COLORTERM:-}" == "24bit" ]]; then
        C_DP1=$'\033[38;2;15;148;136m'   # #0f9488
        C_DP2=$'\033[38;2;19;161;157m'   # #13a19d
        C_DP3=$'\033[38;2;23;173;177m'   # #17adb1
        C_DP4=$'\033[38;2;26;186;197m'   # #1abac5
        C_DP5=$'\033[38;2;30;198;217m'   # #1ec6d9
        C_DP6=$'\033[38;2;34;211;238m'   # #22d3ee
        C_CYAN=$'\033[38;2;34;211;238m'  # #22d3ee
        C_TEAL_L=$'\033[38;2;45;212;191m' # #2dd4bf
        C_WHITE=$'\033[38;2;248;250;252m' # #f8fafc
        C_LIGHT=$'\033[38;2;203;213;225m' # #cbd5e1
        C_MUTED=$'\033[38;2;148;163;184m' # #94a3b8
        C_SLATE=$'\033[38;2;100;116;139m' # #64748b
        C_RULE=$'\033[38;2;71;85;105m'    # #475569
        # A C_GREEN-t a dokypanel-install.sh is használja.
        # shellcheck disable=SC2034
        C_GREEN=$'\033[38;2;52;211;153m'  # #34d399
        C_YELLOW=$'\033[38;2;251;191;36m' # #fbbf24
        C_RED=$'\033[38;2;248;113;113m'   # #f87171
    else
        C_DP1=$'\033[38;5;30m'
        C_DP2=$'\033[38;5;30m'
        C_DP3=$'\033[38;5;37m'
        C_DP4=$'\033[38;5;43m'
        C_DP5=$'\033[38;5;45m'
        C_DP6=$'\033[38;5;45m'
        C_CYAN=$'\033[38;5;45m'
        C_TEAL_L=$'\033[38;5;43m'
        C_WHITE=$'\033[38;5;231m'
        C_LIGHT=$'\033[38;5;252m'
        C_MUTED=$'\033[38;5;247m'
        C_SLATE=$'\033[38;5;243m'
        C_RULE=$'\033[38;5;240m'
        # shellcheck disable=SC2034
        C_GREEN=$'\033[38;5;78m'
        C_YELLOW=$'\033[38;5;214m'
        C_RED=$'\033[38;5;203m'
    fi
else
    C_RESET=""
    C_BOLD=""
    C_DIM=""
    C_DP1=""
    C_DP2=""
    C_DP3=""
    C_DP4=""
    C_DP5=""
    C_DP6=""
    # A C_CYAN-t a dokypanel-install.sh használja.
    # shellcheck disable=SC2034
    C_CYAN=""
    C_TEAL_L=""
    C_WHITE=""
    C_LIGHT=""
    C_MUTED=""
    C_SLATE=""
    C_RULE=""
    # shellcheck disable=SC2034
    C_GREEN=""
    C_YELLOW=""
    C_RED=""
fi

WARNINGS=()

dokypanel_os_label() {
    local os_label="Debian 13 (trixie)"
    if [[ -r /etc/os-release ]]; then
        local os_id="" os_ver="" os_code="" os_name=""
        os_id="$(sed -nE 's/^ID="?([^"]+)"?$/\1/p' /etc/os-release | head -n 1)"
        os_ver="$(sed -nE 's/^VERSION_ID="?([^"]+)"?$/\1/p' /etc/os-release | head -n 1)"
        os_code="$(sed -nE 's/^VERSION_CODENAME="?([^"]+)"?$/\1/p' /etc/os-release | head -n 1)"
        if [[ -n "$os_id" && -n "$os_ver" ]]; then
            case "$os_id" in
                debian) os_name="Debian" ;;
                ubuntu) os_name="Ubuntu" ;;
                *) os_name="${os_id^}" ;;
            esac
            if [[ -n "$os_code" ]]; then
                os_label="${os_name} ${os_ver} (${os_code})"
            else
                os_label="${os_name} ${os_ver}"
            fi
        fi
    fi
    printf '%s' "$os_label"
}

detect_public_ipv4() {
    ip -4 route get 1.1.1.1 2>/dev/null | awk '{for(i=1;i<=NF;i++) if($i=="src"){print $(i+1); exit}}' || true
}

# Public DNS query: asks public resolvers directly, bypassing /etc/hosts and any
# local stub resolver (e.g. systemd-resolved on 127.0.0.53, which also answers
# from /etc/hosts). Returns 0 if a resolver answered (even with an empty answer),
# 1 if none of the public resolvers could be reached.
dns_dig_public() {
    local server out
    command -v dig >/dev/null 2>&1 || return 1
    for server in 1.1.1.1 8.8.8.8 9.9.9.9; do
        if out="$(dig +short +time=2 +tries=1 "$@" @"$server" 2>/dev/null)"; then
            printf '%s\n' "$out"
            return 0
        fi
    done
    return 1
}

resolve_ipv4_a() {
    local host="$1" out
    command -v dig >/dev/null 2>&1 || return 0
    out="$(dns_dig_public A "$host")" || return 1
    printf '%s\n' "$out" | grep -E '^[0-9]+\.[0-9]+\.[0-9]+\.[0-9]+$' || true
    return 0
}

dns_ptr_lookup() {
    local ip="$1" out
    command -v dig >/dev/null 2>&1 || return 0
    out="$(dns_dig_public -x "$ip")" || return 1
    printf '%s\n' "$out" | sed -E 's/\.$//' | head -n 1 | tr '[:upper:]' '[:lower:]' || true
    return 0
}

dokypanel_banner() {
    local version="${1:-}"
    version="${version#v}"

    local os_label
    os_label="$(dokypanel_os_label)"
    local version_line="$os_label"
    if [[ -n "$version" ]]; then
        version_line="v${version} · ${os_label}"
    fi

    local r="$C_RESET" b="$C_BOLD" w="$C_WHITE" l="$C_LIGHT" m="$C_MUTED" s="$C_SLATE" tag="$C_TEAL_L"
    printf '\n'
    printf '  %s%s%s   %s│%s  %sDokyPanel%s\n' "${C_DP1}${b}" '██████╗  ██████╗' "$r" "$s" "$r" "${w}${b}" "$r"
    printf '  %s%s%s  %s│%s  %sSzerverkezelő panel%s\n' "${C_DP2}${b}" '██╔══██╗ ██╔══██╗' "$r" "$s" "$r" "$l" "$r"
    printf '  %s%s%s  %s│%s  %s%s%s\n' "${C_DP3}${b}" '██║  ██║ ██████╔╝' "$r" "$s" "$r" "$m" "$version_line" "$r"
    printf '  %s%s%s   %s│%s\n' "${C_DP4}${b}" '██║  ██║ ██╔═══╝' "$r" "$s" "$r"
    printf '  %s%s%s       %s│%s  %sMinden, amire egy szerverhez szükséged van%s\n' "${C_DP5}${b}" '██████╔╝ ██║' "$r" "$s" "$r" "$tag" "$r"
    printf '  %s%s%s       %s│%s\n' "${C_DP6}${b}" '╚═════╝  ╚═╝' "$r" "$s" "$r"
    printf '\n  %s%s%s\n' "$C_RULE" '────────────────────────────────────────────────────────────────' "$r"
    printf '  %sKészítette: Orosz Zsolt · info@zsolti.hu · https://www.zsolti.hu%s\n\n' "$m" "$r"
}

apply_defaults() {
    PANEL_HOST="${PANEL_HOST:-}"
    SERVER_HOSTNAME="${SERVER_HOSTNAME:-$(hostname -f 2>/dev/null || hostname)}"
    # Optional: only used on a fresh install (no users yet). Can be changed in the panel later.
    ADMIN_EMAIL="${ADMIN_EMAIL:-admin@${SERVER_HOSTNAME}}"
    ADMIN_NAME="${ADMIN_NAME:-Admin}"
    TIMEZONE="${TIMEZONE:-Europe/Budapest}"
    PHP_VERSIONS="${PHP_VERSIONS:-8.4 8.5}"
    PHP_EXTS_EXTRA="${PHP_EXTS_EXTRA:-}"
    DEFAULT_PHP="${DEFAULT_PHP:-8.4}"
    LETSENCRYPT_EMAIL="${LETSENCRYPT_EMAIL:-}"
    SWAP_SIZE_MB="${SWAP_SIZE_MB:-auto}"
    PANEL_DIR="${PANEL_DIR:-/opt/dokypanel/panel}"
    AGENT_DIR="${AGENT_DIR:-/opt/dokypanel/agent}"
    CONF_DIR="${CONF_DIR:-/etc/dokypanel}"
    STATE_DIR="${STATE_DIR:-/var/lib/dokypanel}"
    LOG_DIR="${LOG_DIR:-/var/log/dokypanel}"
    ACME_WEBROOT="${ACME_WEBROOT:-/var/lib/acme}"
    SKIP_ACME="${SKIP_ACME:-no}"
}

# Total physical memory in MiB (conservative fallback if /proc/meminfo is missing).
system_total_mem_mb() {
    local kb=""
    kb="$(awk '/^MemTotal:/ {print $2; exit}' /proc/meminfo 2>/dev/null || true)"
    if [[ "$kb" =~ ^[0-9]+$ ]] && (( kb > 0 )); then
        printf '%d\n' $(( kb / 1024 ))
    else
        printf '1024\n'
    fi
}

# Automatikus swap méret RAM szerint (MB): 2 GB-ig 2 GB, 8 GB-ig 4 GB, felette 8 GB.
swap_target_mb() {
    local mem_mb="${1:-1024}"
    if (( mem_mb <= 2048 )); then
        printf '2048\n'
    elif (( mem_mb <= 8192 )); then
        printf '4096\n'
    else
        printf '8192\n'
    fi
}

# MariaDB InnoDB buffer pool: a RAM ~25%-a, 256 MB alsó és 2 GB felső korláttal.
db_buffer_pool_mb() {
    local mem_mb="${1:-1024}" pool
    pool=$(( mem_mb / 4 ))
    (( pool < 256 )) && pool=256
    (( pool > 2048 )) && pool=2048
    printf '%d\n' "$pool"
}

# APCu shared memory PHP-verziónként: 64 MB (memóriatakarékos alapértelmezés).
apcu_shm_mb() {
    printf '64\n'
}

# ClamAV: a víruskeresés aktív marad, de frissítéskor ne töltsön be egyszerre
# két teljes vírusadatbázist memóriába.
apply_clamav_tuning() {
    local conf="/etc/clamav/clamd.conf"
    [[ -f "$conf" ]] || return 0
    local tmp
    tmp="$(mktemp)"
    grep -vE '^[[:space:]]*ConcurrentDatabaseReload([[:space:]]|$)' "$conf" >"$tmp" || true
    printf '\n# DokyPanel: ne töltse be egyszerre a régi és az új vírusadatbázist\nConcurrentDatabaseReload no\n' >>"$tmp"
    if ! cmp -s "$tmp" "$conf"; then
        cat "$tmp" >"$conf"
        if systemctl is-active --quiet clamav-daemon 2>/dev/null; then
            run_quiet systemctl restart clamav-daemon || warn "A ClamAV újraindítása sikertelen a memória-beállítás után"
        fi
    fi
    rm -f "$tmp"
}

# A ClamAV frissítő daemon mellett a külön "once" egységek ugyanarra a
# naplófájlra kérnek zárolást, ezért bootkor ütközhetnek. Csak ezeket
# kapcsoljuk ki; a védelmet adó clamav-daemon és clamav-freshclam megmarad.
disable_clamav_freshclam_once() {
    systemctl disable --now \
        clamav-freshclam-once.timer clamav-freshclam-once.service >>"$LOG_FILE" 2>&1 || true
}

clamav_database_present() {
    local db
    for db in main.cvd main.cld daily.cvd daily.cld; do
        [[ -f "/var/lib/clamav/${db}" ]] && return 0
    done
    return 1
}

# A ClamAV daemon és a frissítő legyen enabled, és ha van szignatúra-adatbázis,
# aktívan fusson. Ha friss telepítésnél még nincs adatbázis, egyszeri
# letöltéssel pótoljuk, hogy a daemon már az első rebootkor elindulhasson.
ensure_clamav_services_enabled() {
    apt_installed clamav-daemon || return 0
    disable_clamav_freshclam_once
    systemctl enable clamav-freshclam clamav-daemon >>"$LOG_FILE" 2>&1 \
        || warn "A ClamAV szolgáltatások engedélyezése sikertelen"

    if ! systemctl is-active --quiet clamav-freshclam 2>/dev/null; then
        systemctl start clamav-freshclam >>"$LOG_FILE" 2>&1 \
            || warn "A clamav-freshclam indítása sikertelen"
    fi

    if ! clamav_database_present; then
        # A frissítő daemon zárolja a naplófájlt, ezért az egyszeri letöltés
        # idejére leállítjuk, majd utána újraindítjuk.
        systemctl stop clamav-freshclam >>"$LOG_FILE" 2>&1 || true
        if command -v freshclam >/dev/null 2>&1; then
            log "ClamAV szignatúra-adatbázis letöltése"
            if ! timeout 300 freshclam --quiet >>"$LOG_FILE" 2>&1; then
                warn "A ClamAV szignatúra-adatbázis letöltése nem sikerült; a frissítő később újrapróbálja"
            fi
        fi
        systemctl start clamav-freshclam >>"$LOG_FILE" 2>&1 \
            || warn "A clamav-freshclam indítása sikertelen"
    fi

    if clamav_database_present; then
        if ! systemctl is-active --quiet clamav-daemon 2>/dev/null; then
            systemctl start clamav-daemon >>"$LOG_FILE" 2>&1 \
                || warn "A clamav-daemon indítása sikertelen"
        fi
    else
        warn "A ClamAV szignatúra-adatbázis még nincs meg; a clamav-daemon a letöltés után indítható"
    fi
}

# A helyi Postfix ne legyen nyílt relay a weboldalak/unprivileged folyamatok felé.
# A karbantartási leveleket az agent rootként a sendmail wrapperen keresztül adja fel.
apply_postfix_local_hardening() {
    command -v postconf >/dev/null 2>&1 || return 0
    [[ -f /etc/postfix/main.cf ]] || return 0
    if ! postconf -e \
        "mynetworks =" \
        "authorized_submit_users = root" \
        "smtpd_relay_restrictions = permit_sasl_authenticated defer_unauth_destination" \
        "smtpd_recipient_restrictions = permit_sasl_authenticated reject_unauth_destination" >>"$LOG_FILE" 2>&1; then
        warn "A Postfix helyi relay szűkítése sikertelen"
        return 0
    fi
    local p resolved group
    group="postdrop"
    getent group postdrop >/dev/null 2>&1 || group="root"
    for p in /usr/sbin/sendmail /usr/sbin/postdrop; do
        [[ -e "$p" ]] || continue
        resolved="$(readlink -f "$p" 2>/dev/null || printf '%s' "$p")"
        [[ -n "$resolved" && -e "$resolved" ]] || continue
        chown "root:${group}" "$resolved" 2>/dev/null || true
        chmod 2750 "$resolved" 2>/dev/null || true
    done
    if [[ -f /var/spool/postfix/etc/resolv.conf ]]; then
        chown root:root /var/spool/postfix/etc/resolv.conf 2>/dev/null || true
        chmod 0644 /var/spool/postfix/etc/resolv.conf 2>/dev/null || true
    fi
    local pcheck_out pcheck_rc=0
    pcheck_out="$(postfix check 2>&1)" || pcheck_rc=$?
    # A szándékosan root-only (2750) postdrop miatt a postfix check ismert
    # figyelmeztetése nem hiba, ezért nem szemeteljük vele a telepítő naplóját.
    if [[ -n "$pcheck_out" ]]; then
        printf '%s\n' "$pcheck_out" \
            | grep -vF 'postfix/postlog: warning: not set-gid or not owner+group+world executable: /usr/sbin/postdrop' \
            >>"$LOG_FILE" || true
    fi
    if (( pcheck_rc == 0 )); then
        if systemctl is-active --quiet postfix 2>/dev/null; then
            run_quiet systemctl reload postfix || warn "A Postfix újratöltése sikertelen a helyi relay szűkítése után"
        fi
    else
        warn "A Postfix konfiguráció ellenőrzése sikertelen a helyi relay szűkítése után"
    fi
}

# A ClamAV socket csak a clamav csoport számára legyen elérhető; a Rspamd _rspamd
# felhasználója tagként kap hozzáférést (a ClamAV AppArmor profilja miatt Unix socket).
apply_clamav_socket_hardening() {
    local conf="/etc/clamav/clamd.conf"
    [[ -f "$conf" ]] || return 0
    if ! getent group clamav >/dev/null 2>&1; then
        warn "A clamav csoport nem található, a ClamAV socket jogosultsága nem szűkíthető"
        return 0
    fi
    local tmp changed=0 rspamd_changed=0 socket_changed=0
    tmp="$(mktemp)"
    grep -vE '^[[:space:]]*LocalSocket(Mode|Group)([[:space:]]|$)' "$conf" >"$tmp" || true
    printf '\n# DokyPanel: a ClamAV socket csak a clamav csoportnak legyen elérhető\nLocalSocketGroup clamav\nLocalSocketMode 0660\n' >>"$tmp"
    if ! cmp -s "$tmp" "$conf"; then
        cat "$tmp" >"$conf"
        changed=1
    fi
    rm -f "$tmp"

    # Debian 13-on a socketet a clamav-daemon.socket systemd unit aktiválja,
    # ilyenkor a clamd.conf LocalSocketMode beállítását a systemd felülírja
    # (alapértelmezésben 0666). Ezért a socket unitnak külön drop-in kell.
    local socket_dropin="/etc/systemd/system/clamav-daemon.socket.d/10-dokypanel.conf"
    install -d -m 0755 /etc/systemd/system/clamav-daemon.socket.d
    tmp="$(mktemp)"
    cat >"$tmp" <<'EOF'
[Socket]
SocketUser=clamav
SocketGroup=clamav
SocketMode=0660
EOF
    if [[ ! -f "$socket_dropin" ]] || ! cmp -s "$tmp" "$socket_dropin"; then
        install -m 0644 -o root -g root "$tmp" "$socket_dropin"
        socket_changed=1
    fi
    rm -f "$tmp"

    if id _rspamd >/dev/null 2>&1; then
        if ! id -nG _rspamd 2>/dev/null | tr ' ' '\n' | grep -qx clamav; then
            if usermod -aG clamav _rspamd >>"$LOG_FILE" 2>&1; then
                rspamd_changed=1
            else
                warn "A _rspamd felvétele a clamav csoportba sikertelen"
            fi
        fi
    fi
    if (( socket_changed == 1 )); then
        run_quiet systemctl daemon-reload || warn "A systemd daemon-reload sikertelen a ClamAV socket beállítása után"
        if systemctl cat clamav-daemon.socket >/dev/null 2>&1; then
            run_quiet systemctl try-restart clamav-daemon.socket || warn "A ClamAV socket újraindítása sikertelen a jogosultság beállítása után"
        fi
    fi
    if (( changed == 1 || socket_changed == 1 )) && systemctl is-active --quiet clamav-daemon 2>/dev/null; then
        run_quiet systemctl try-restart clamav-daemon || warn "A ClamAV újraindítása sikertelen a socket jogosultság beállítása után"
    fi
    if (( changed == 1 || socket_changed == 1 || rspamd_changed == 1 )) && systemctl is-active --quiet rspamd 2>/dev/null; then
        run_quiet systemctl restart rspamd || warn "A Rspamd újraindítása sikertelen a ClamAV socket frissítése után"
    fi
}

# Rspamd: a localhost TCP listenerek ne fogadjanak privilegizált fájl/shm
# bemeneteket, a Bayes/fuzzy Redis backend pedig a jelszavas helyi Redishez
# kapcsolódjon. Hiba esetén a korábbi fájlok visszaállnak, és nem restartolunk.
apply_rspamd_hardening() {
    local local_dir="/etc/rspamd/local.d"
    [[ -d "$local_dir" ]] || return 0
    if ! id _rspamd >/dev/null 2>&1 || ! command -v rspamadm >/dev/null 2>&1; then
        return 0
    fi
    # A DKIM könyvtár és kulcsok root tulajdonúak maradnak, az _rspamd csak
    # csoportjogosultsággal olvashatja őket (nem írhat symlinket a könyvtárba).
    install -d -m 0750 -o root -g _rspamd /var/lib/rspamd/dkim >>"$LOG_FILE" 2>&1 || warn "A DKIM könyvtár jogosultságának beállítása sikertelen"
    if [[ -d /var/lib/rspamd/dkim ]]; then
        find /var/lib/rspamd/dkim -mindepth 1 -maxdepth 1 -type f -name '*.key' \
            -exec chown root:_rspamd {} + -exec chmod 0640 {} + >>"$LOG_FILE" 2>&1 || warn "A DKIM kulcsok jogosultságának beállítása sikertelen"
    fi
    local backup_dir changed=0
    backup_dir="$(mktemp -d)"
    local worker_content="# DokyPanel: ne fogadjon privilegizált fájl/shm bemenetet a TCP listenereken
allow_file_and_shm_inputs = false;"
    rspamd_install_local_file() {
        local path="$1" mode="$2" group="$3" content="$4"
        local tmp
        tmp="$(mktemp)"
        printf '%s\n' "$content" >"$tmp"
        if [[ ! -f "$path" ]] || ! cmp -s "$tmp" "$path"; then
            if [[ -f "$path" ]]; then
                cp -a "$path" "$backup_dir/$(basename "$path")"
            else
                : >"$backup_dir/$(basename "$path").absent"
            fi
            install -m "$mode" -o root -g "$group" "$tmp" "$path"
            changed=1
        fi
        rm -f "$tmp"
    }
    local worker
    for worker in normal controller proxy; do
        rspamd_install_local_file "$local_dir/worker-$worker.inc" 0644 root "$worker_content"
    done
    # A systemd-resolved stub (127.0.0.53) NOERROR-t adott a DNSBL tesztekre a várt
    # NXDOMAIN helyett, ezért a Rspamd közvetlenül a helyi BIND-et kérdezze.
    rspamd_install_local_file "$local_dir/options.inc" 0644 root '# DokyPanel: DNSBL-ellenőrzésekhez a helyi BIND-et használjuk
# (a systemd-resolved stub 127.0.0.53 a DNSBL tesztekre NOERROR-t adott NXDOMAIN helyett).
dns {
  nameserver = ["127.0.0.1"];
}
# A CLAMAV és más szimbólumok lehetnek 10-17 mp-esek, ezért ne 8 mp legyen a végrehajtási keret.
task_timeout = 20s;'
    local redis_pass=""
    if [[ -f "$CONF_DIR/redis.env" ]]; then
        redis_pass="$(sed -nE 's/^REDIS_PASS=([^[:space:]]+).*/\1/p' "$CONF_DIR/redis.env" | tail -n1)"
    fi
    if [[ -n "$redis_pass" ]]; then
        rspamd_install_local_file "$local_dir/redis.conf" 0640 _rspamd "# DokyPanel: Rspamd Redis backend (helyi, jelszavas Redis)
servers = \"127.0.0.1:6379\";
password = \"${redis_pass}\";
timeout = 2s;"
    else
        warn "A Rspamd Redis konfigurációjához nem található a Redis jelszó"
    fi
    unset -f rspamd_install_local_file
    if (( changed == 1 )); then
        if rspamadm configtest >>"$LOG_FILE" 2>&1; then
            if systemctl is-active --quiet rspamd 2>/dev/null; then
                run_quiet systemctl restart rspamd || warn "A Rspamd újraindítása sikertelen a konfiguráció frissítése után"
            fi
        else
            warn "A Rspamd konfiguráció ellenőrzése sikertelen, a módosítások visszaállítva"
            local f
            for f in "$backup_dir"/*.absent; do
                [[ -e "$f" ]] || continue
                rm -f "$local_dir/$(basename "$f" .absent)"
            done
            for f in "$backup_dir"/*; do
                [[ -f "$f" ]] || continue
                if [[ "$f" == *.absent ]]; then
                    continue
                fi
                cp -a "$f" "$local_dir/$(basename "$f")"
            done
        fi
    fi
    rm -rf "$backup_dir"
}

# A Roundcube ne a szerver saját nyilvános IP-jén keresztül érje el a helyi
# Dovecot/Postfix szolgáltatásokat, különben a fail2ban dovecot jail a hibás
# webmail-belépéseknél a szerver saját IP-jét tilthatná ki. A tanúsítvány-ellenőrzés
# a mail.<host> peer_name használatával marad bekapcsolva. A webmail brute force
# ellen a Roundcube saját userlogins.log naplójára külön fail2ban jail figyel.
normalize_roundcube_loopback_config() {
    local rc_conf="$1" mail_host="$2" php_script tmp
    command -v php >/dev/null 2>&1 || { warn "A PHP nem érhető el a Roundcube konfiguráció normalizálásához"; return 0; }
    php_script="$(mktemp /tmp/dokypanel-roundcube.XXXXXX.php)" || return 1
    tmp="$(mktemp "${rc_conf}.dokypanel.XXXXXX")" || { rm -f "$php_script"; return 1; }
    cat >"$php_script" <<'PHP'
<?php
$file = $argv[1];
$out = $argv[2];
$mailHost = $argv[3];
$src = @file_get_contents($file);
if ($src === false) {
    fwrite(STDERR, "cannot read config\n");
    exit(2);
}
$src = preg_replace('/^\/\/ DokyPanel: Roundcube loopback[^\n]*\n?/m', '', $src);
$patterns = [
    '/^[ \t]*\$config\[[\'"](?:imap_host|smtp_host|log_driver|log_logins|log_dir)[\'"]\][ \t]*=[^\n]*;\r?\n?/m',
    '/^[ \t]*\$config\[[\'"](?:imap_conn_options|smtp_conn_options)[\'"]\][ \t]*=\s*\[.*?\];[ \t]*\r?\n?/ms',
];
$src = preg_replace($patterns, '', (string) $src);
if ($src === null) {
    fwrite(STDERR, "regex failed\n");
    exit(3);
}
$escapedHost = str_replace(['\\', "'"], ['\\\\', "\\'"], $mailHost);
$block = "// DokyPanel: Roundcube loopback a helyi Dovecot/Postfix felé (fail2ban önbannolás ellen)\n"
    . "\$config['imap_host'] = ['ssl://127.0.0.1:993'];\n"
    . "\$config['smtp_host'] = 'tls://127.0.0.1:587';\n"
    . "\$config['imap_conn_options'] = [\n"
    . "    'ssl' => [\n"
    . "        'verify_peer' => true,\n"
    . "        'verify_peer_name' => true,\n"
    . "        'allow_self_signed' => false,\n"
    . "        'peer_name' => '{$escapedHost}',\n"
    . "    ],\n"
    . "];\n"
    . "\$config['smtp_conn_options'] = [\n"
    . "    'ssl' => [\n"
    . "        'verify_peer' => true,\n"
    . "        'verify_peer_name' => true,\n"
    . "        'allow_self_signed' => false,\n"
    . "        'peer_name' => '{$escapedHost}',\n"
    . "    ],\n"
    . "];\n"
    . "\$config['log_driver'] = 'file';\n"
    . "\$config['log_logins'] = true;\n"
    . "\$config['log_dir'] = '/var/log/roundcube';\n";
$normalized = rtrim((string) $src) . "\n\n" . $block;
if ($normalized === file_get_contents($file)) {
    exit(0);
}
if (file_put_contents($out, $normalized) === false) {
    fwrite(STDERR, "cannot write normalized config\n");
    exit(4);
}
PHP
    if ! php "$php_script" "$rc_conf" "$tmp" "$mail_host"; then
        rm -f "$php_script" "$tmp"
        warn "A Roundcube konfiguráció normalizálása sikertelen"
        return 0
    fi
    rm -f "$php_script"
    if [[ ! -s "$tmp" ]]; then
        rm -f "$tmp"
        return 0
    fi
    if ! php -l "$tmp" >>"$LOG_FILE" 2>&1; then
        rm -f "$tmp"
        warn "A normalizált Roundcube konfiguráció szintaxisellenőrzése sikertelen"
        return 0
    fi
    chown root:www-data "$tmp" 2>/dev/null || true
    chmod 0640 "$tmp" 2>/dev/null || true
    mv -f "$tmp" "$rc_conf" || { rm -f "$tmp"; warn "A Roundcube konfiguráció mentése sikertelen"; return 0; }
}

apply_roundcube_hardening() {
    local rc_conf="/etc/roundcube/config.inc.php"
    [[ -f "$rc_conf" ]] || return 0
    local mail_host="mail.${SERVER_HOSTNAME:-$(hostname -f 2>/dev/null || hostname)}"
    normalize_roundcube_loopback_config "$rc_conf" "$mail_host"
    if command -v mariadb >/dev/null 2>&1; then
        mariadb -e "UPDATE \`dokypanel_webmail\`.\`users\` SET \`mail_host\` = '127.0.0.1' WHERE \`mail_host\` <> '127.0.0.1';" >>"$LOG_FILE" 2>&1 \
            || warn "A Roundcube felhasználói mail_host frissítése sikertelen"
    fi
    install -d -m 0750 -o www-data -g www-data /var/log/roundcube
    touch /var/log/roundcube/userlogins.log
    chown www-data:www-data /var/log/roundcube/userlogins.log
    chmod 0640 /var/log/roundcube/userlogins.log
    write_conf /etc/fail2ban/filter.d/roundcube-auth.conf 0644 root:root <<'EOF'
[Definition]
failregex = Failed login for .* from <HOST> in session [^ ]+ \(error: \d+\)
ignoreregex =
EOF
    write_conf /etc/fail2ban/jail.d/dokypanel-roundcube.conf 0644 root:root <<'EOF'
[roundcube-auth]
enabled = true
filter = roundcube-auth
backend = auto
logpath = /var/log/roundcube/userlogins.log
port = http,https
maxretry = 5
findtime = 10m
EOF
    write_conf /etc/logrotate.d/dokypanel-roundcube 0644 root:root <<'EOF'
/var/log/roundcube/*.log {
    weekly
    rotate 8
    compress
    missingok
    notifempty
    copytruncate
    create 0640 www-data www-data
}
EOF
    if command -v fail2ban-client >/dev/null 2>&1; then
        systemctl restart fail2ban >>"$LOG_FILE" 2>&1 || warn "A fail2ban újraindítása sikertelen a Roundcube jail után"
    fi
}

# Meglévő telepítések Dovecot-kvótájának bekapcsolása. A friss telepítés a mail
# szakaszban már eleve kvótás konfigurációt ír; ez a migráció a korábbi
# telepítések dovecot.conf fájlját egészíti ki ellenőrzötten.
apply_existing_mail_quota_config() {
    local conf="${1:-/etc/dovecot/dovecot.conf}"
    [[ -f "$conf" ]] || return 0
    if grep -q 'DokyPanel: postfiók-kvóta' "$conf"; then
        return 0
    fi
    command -v php >/dev/null 2>&1 || { warn "A PHP nem érhető el a Dovecot kvóta migrációjához"; return 0; }
    command -v doveconf >/dev/null 2>&1 || { warn "A doveconf nem érhető el a Dovecot kvóta migrációjához"; return 0; }
    local php_script tmp
    php_script="$(mktemp /tmp/dokypanel-dovecot-quota.XXXXXX.php)" || return 1
    tmp="$(mktemp "$(dirname "$conf")/.dovecot.conf.dokypanel.XXXXXX")" || { rm -f "$php_script"; return 1; }
    cat >"$php_script" <<'PHP'
<?php
$file = $argv[1];
$out = $argv[2];
$src = @file_get_contents($file);
if ($src === false) {
    fwrite(STDERR, "cannot read dovecot config\n");
    exit(2);
}
if (strpos($src, '# DokyPanel: postfiók-kvóta') !== false) {
    exit(0);
}
$oldQuery = "  query = SELECT CONCAT('/var/vmail/', d.domain, '/', m.local_part) AS home FROM mail_mailboxes m JOIN mail_domains d ON d.id = m.domain_id WHERE m.email = '%{user}' AND m.active = 1";
$newQuery = "  query = SELECT CONCAT('/var/vmail/', d.domain, '/', m.local_part) AS home, CONCAT(m.quota_mb * 1024 * 1024, 'B') AS quota_storage_size FROM mail_mailboxes m JOIN mail_domains d ON d.id = m.domain_id WHERE m.email = '%{user}' AND m.active = 1";
$queryCount = 0;
$src = str_replace($oldQuery, $newQuery, $src, $queryCount);
if ($queryCount !== 1) {
    fwrite(STDERR, "userdb query not found\n");
    exit(3);
}
$newLmtp = "protocol imap {\n  mail_plugins {\n    quota = yes\n    imap_quota = yes\n  }\n}\n\n"
    . "protocol pop3 {\n  mail_plugins {\n    quota = yes\n  }\n}\n\n"
    . "protocol lmtp {\n  mail_plugins {\n    quota = yes\n    sieve = yes\n  }\n}";
$lmtpCount = 0;
$src = preg_replace('/protocol lmtp \{\s*mail_plugins = sieve\s*\}/', $newLmtp, (string) $src, -1, $lmtpCount);
if ($src === null || $lmtpCount !== 1) {
    fwrite(STDERR, "lmtp block not found\n");
    exit(4);
}
$block = "\n# DokyPanel: postfiók-kvóta\n"
    . "mail_plugins {\n  quota = yes\n}\n"
    . "quota_storage_size = 1G\n"
    . "quota \"User quota\" {\n}\n";
$normalized = rtrim((string) $src) . "\n" . $block;
if (file_put_contents($out, $normalized) === false) {
    fwrite(STDERR, "cannot write normalized dovecot config\n");
    exit(5);
}
PHP
    if ! php "$php_script" "$conf" "$tmp"; then
        rm -f "$php_script" "$tmp"
        warn "A Dovecot kvóta konfiguráció migrációja sikertelen"
        return 0
    fi
    rm -f "$php_script"
    if [[ ! -s "$tmp" ]]; then
        rm -f "$tmp"
        return 0
    fi
    if ! doveconf -n -c "$tmp" >>"$LOG_FILE" 2>&1; then
        rm -f "$tmp"
        warn "A Dovecot kvóta konfiguráció ellenőrzése sikertelen, a módosítás visszaállítva"
        return 0
    fi
    chown root:dovecot "$tmp" 2>/dev/null || true
    chmod 0640 "$tmp" 2>/dev/null || true
    if ! mv -f "$tmp" "$conf"; then
        rm -f "$tmp"
        warn "A Dovecot kvóta konfiguráció mentése sikertelen"
        return 0
    fi
    run_quiet systemctl try-reload-or-restart dovecot || warn "A Dovecot újratöltése sikertelen a kvóta beállítása után"
    log "Dovecot postafiók-kvóta beállítás migrálva"
}

# Meglévő szerverek biztonsági beállításainak frissítése panel-önfrissítéskor.
apply_existing_security_hardening() {
    apply_postfix_local_hardening
    apply_clamav_socket_hardening
    apply_rspamd_hardening
    apply_roundcube_hardening
    # A régi webmail-vhost Host-header alapú átirányításának kanonizálása.
    local mail_vhost="/etc/apache2/sites-available/dokypanel-mail.conf"
    if [[ -f "$mail_vhost" ]] && grep -qF 'https://%{HTTP_HOST}%{REQUEST_URI}' "$mail_vhost"; then
        sed -i -E 's#https://%\{HTTP_HOST\}%\{REQUEST_URI\}#https://%{SERVER_NAME}%{REQUEST_URI}#g' "$mail_vhost"
        if apache2ctl configtest >>"$LOG_FILE" 2>&1; then
            run_quiet systemctl reload apache2 || warn "Az Apache újratöltése sikertelen a webmail átirányítás javítása után"
        else
            warn "Az Apache konfigurációtesztje sikertelen a webmail átirányítás javítása után"
        fi
    fi
}

# Meglévő szerverek memória-beállításainak frissítése panel-önfrissítéskor.
apply_existing_memory_tuning() {
    local mem_mb db_pool_mb apcu_mb conf tmp
    mem_mb="$(system_total_mem_mb)"
    db_pool_mb="$(db_buffer_pool_mb "$mem_mb")"
    apcu_mb="$(apcu_shm_mb "$mem_mb")"

    if [[ -d /etc/mysql/mariadb.conf.d ]]; then
        conf="/etc/mysql/mariadb.conf.d/60-dokypanel.cnf"
        tmp="$(mktemp)"
        cat >"$tmp" <<EOF
# DokyPanel MariaDB beállítások
[mysqld]
bind-address = 127.0.0.1
character-set-server = utf8mb4
collation-server = utf8mb4_unicode_ci
# RAM-arányos InnoDB buffer pool (${mem_mb} MB RAM)
innodb_buffer_pool_size = ${db_pool_mb}M
EOF
        if [[ ! -f "$conf" ]] || ! cmp -s "$tmp" "$conf"; then
            mkdir -p "$(dirname "$conf")"
            cat "$tmp" >"$conf"
            chmod 0644 "$conf"
            chown root:root "$conf"
            if systemctl is-active --quiet mariadb 2>/dev/null; then
                run_quiet systemctl restart mariadb || warn "A MariaDB újraindítása sikertelen a memória-beállítás után"
            fi
        fi
        rm -f "$tmp"
    fi

    local vdir v name f before after changed
    for vdir in /etc/php/*/fpm; do
        [[ -d "$vdir" ]] || continue
        v="$(basename "$(dirname "$vdir")")"
        changed=0
        for name in dokypanel.conf dokypanel-pma.conf dokypanel-webmail.conf; do
            f="$vdir/pool.d/$name"
            [[ -f "$f" ]] || continue
            before="$(sha256sum "$f" | awk '{print $1}')"
            case "$name" in
                dokypanel.conf)
                    sed -i -E 's/^pm\.start_servers = 2$/pm.start_servers = 1/; s/^pm\.max_spare_servers = 4$/pm.max_spare_servers = 2/' "$f"
                    ;;
                dokypanel-pma.conf)
                    sed -i -E 's/^pm\.max_spare_servers = 2$/pm.max_spare_servers = 1/' "$f"
                    ;;
                dokypanel-webmail.conf)
                    sed -i -E 's/^pm\.start_servers = 2$/pm.start_servers = 1/; s/^pm\.max_spare_servers = 3$/pm.max_spare_servers = 2/' "$f"
                    ;;
            esac
            after="$(sha256sum "$f" | awk '{print $1}')"
            [[ "$before" != "$after" ]] && changed=1
        done
        for f in "$vdir"/pool.d/dokypanel-site-*.conf; do
            [[ -f "$f" ]] || continue
            before="$(sha256sum "$f" | awk '{print $1}')"
            sed -i -E 's/^pm\.start_servers = 2$/pm.start_servers = 1/; s/^pm\.max_spare_servers = 3$/pm.max_spare_servers = 2/' "$f"
            after="$(sha256sum "$f" | awk '{print $1}')"
            [[ "$before" != "$after" ]] && changed=1
        done
        f="$vdir/conf.d/99-dokypanel-php.ini"
        if [[ -f "$f" ]] && grep -qE '^apc\.shm_size=' "$f" && ! grep -qE "^apc\.shm_size=${apcu_mb}M$" "$f"; then
            sed -i -E "s/^apc\.shm_size=.*/apc.shm_size=${apcu_mb}M/" "$f"
            changed=1
        fi
        if [[ "$changed" == "1" ]] && systemctl is-active --quiet "php${v}-fpm" 2>/dev/null; then
            if "/usr/sbin/php-fpm${v}" -t >>"$LOG_FILE" 2>&1; then
                run_quiet systemctl reload "php${v}-fpm" || warn "A php${v}-fpm újratöltése sikertelen a memória-beállítás után"
            else
                warn "A php${v}-fpm konfiguráció tesztje sikertelen a memória-beállítás után"
            fi
        fi
    done

    apply_clamav_tuning
}

# Meglévő telepítések idempotens migrációinak központi belépési pontja.
# Ezt futtatja a panel önfrissítője (--stage migrate), és ide kell felvenni
# minden olyan rendszerbeállítás-javítást, amelynek meglévő szerveren is
# érvényesülnie kell. Friss telepítésnél a megfelelő szakaszok külön is lefuttatják.
apply_existing_update_migrations() {
    apply_existing_memory_tuning
    apply_existing_security_hardening
    apply_existing_mail_quota_config
    ensure_clamav_services_enabled
    apply_serial_getty_fix
}

# Hibás soros konzol (VPS-eken gyakori): ha a serial-getty@ttyS0 folyamatosan
# "failed to get terminal attributes" hibát ír a naplóba, maszkoljuk, hogy ne
# szemetelje a journalt. Csak akkor nyúlunk hozzá, ha a hiba tényleg fennáll.
apply_serial_getty_fix() {
    if journalctl -u serial-getty@ttyS0.service --since '10 minutes ago' --no-pager 2>/dev/null \
        | grep -q 'failed to get terminal attributes'; then
        if systemctl is-active --quiet serial-getty@ttyS0.service 2>/dev/null; then
            log "Hibás soros konzol (serial-getty@ttyS0) maszkolása"
            run_quiet systemctl stop serial-getty@ttyS0.service || true
            run_quiet systemctl mask serial-getty@ttyS0.service || true
        fi
    fi
}

# ensure_selfsigned_cert HOST – create /etc/ssl/dokypanel/<host>.{crt,key} when missing.
# Used as a fallback when Let's Encrypt is not reachable yet (DNS not pointing here) or skipped.
ensure_selfsigned_cert() {
    local host="$1" dir="/etc/ssl/dokypanel"
    install -d -m 0700 -o root -g root "$dir"
    if [[ ! -s "$dir/$host.crt" || ! -s "$dir/$host.key" ]]; then
        openssl req -x509 -nodes -newkey rsa:2048 -days 3650 -subj "/CN=${host}" \
            -addext "subjectAltName=DNS:${host}" \
            -keyout "$dir/$host.key" -out "$dir/$host.crt" >>"$LOG_FILE" 2>&1 \
            || die "Önaláírt tanúsítvány generálása sikertelen (${host})"
    fi
    # A privát kulcs csak root számára olvasható; a tanúsítvány nyilvános lehet.
    chown root:root "$dir/$host.key" "$dir/$host.crt"
    chmod 0600 "$dir/$host.key"
    chmod 0644 "$dir/$host.crt"
}

_ts() { date '+%Y-%m-%d %H:%M:%S'; }

log() {
    local msg="$*"
    printf '[%s] %s\n' "$(_ts)" "$msg" >>"$LOG_FILE" 2>/dev/null || true
    printf '  %s·%s %s\n' "$C_DIM" "$C_RESET" "$msg"
}

remember_warning() {
    local msg="$*"
    WARNINGS+=("$msg")
    printf '[%s] WARN: %s\n' "$(_ts)" "$msg" >>"$LOG_FILE" 2>/dev/null || true
}

warn() {
    local msg="$*"
    remember_warning "$msg"
    printf '  %s! %s%s\n' "$C_YELLOW" "$msg" "$C_RESET" >&2
}

die() {
    local msg="$*"
    printf '[%s] ERROR: %s\n' "$(_ts)" "$msg" >>"$LOG_FILE" 2>/dev/null || true
    printf '  %s✗ %s%s\n' "$C_RED" "$msg" "$C_RESET" >&2
    if [[ -n "${LOG_FILE:-}" ]]; then
        printf '  %sRészletek: %s%s\n' "$C_DIM" "$LOG_FILE" "$C_RESET" >&2
    fi
    exit 1
}

require_root() {
    [[ "$(id -u)" -eq 0 ]] || die "A telepítőt rootként kell futtatni."
}

ensure_layout() {
    # A $STATE_DIR-t szándékosan nem hozzuk létre itt: a dokypanel rendszerfelhasználó
    # useradd --create-home-ja készíti el, így friss telepítésnél nincs "already exists"
    # figyelmeztetés, meglévő könyvtárnál viszont továbbra is látszik.
    mkdir -p "$(dirname "$LOG_FILE")" "$CONF_DIR" "$LOG_DIR" /run/dokypanel "$ACME_WEBROOT" /opt/dokypanel
    chmod 0750 "$CONF_DIR" "$LOG_DIR"
    if [[ -d "$STATE_DIR" ]]; then
        chmod 0750 "$STATE_DIR"
    fi
}

# run CMD... – run a command, append its output to the log, abort on failure.
run() {
    local out
    if ! out="$("$@" 2>&1)"; then
        printf '%s\n' "$out" >>"$LOG_FILE" 2>/dev/null || true
        printf '  %s✗ parancs sikertelen: %s%s\n' "$C_RED" "$*" "$C_RESET" >&2
        printf '%s\n' "$out" | tail -n 25 >&2
        printf '  %sRészletek: %s%s\n' "$C_DIM" "$LOG_FILE" "$C_RESET" >&2
        exit 1
    fi
    if [[ -n "$out" ]]; then
        printf '%s\n' "$out" >>"$LOG_FILE" 2>/dev/null || true
    fi
}

# run_quiet CMD... – like run, but suppresses normal output (--verbose streams it).
run_quiet() {
    if [[ "${DOKYPANEL_VERBOSE:-0}" == "1" ]]; then
        local out
        if ! out="$("$@" 2>&1)"; then
            printf '%s\n' "$out" | tee -a "$LOG_FILE" >&2
            die "parancs sikertelen: $* (részletek: $LOG_FILE)"
        fi
        if [[ -n "$out" ]]; then
            printf '%s\n' "$out" | tee -a "$LOG_FILE"
        fi
        return 0
    fi
    "$@" >>"$LOG_FILE" 2>&1 || die "parancs sikertelen: $* (részletek: $LOG_FILE)"
}

apt_prepare() {
    export DEBIAN_FRONTEND=noninteractive
    apt-get update -qq >>"$LOG_FILE" 2>&1 || die "apt-get update sikertelen"
}

# apt_install [-q] PKG...
apt_install() {
    export DEBIAN_FRONTEND=noninteractive
    local quiet=0
    if [[ "${1:-}" == "-q" ]]; then quiet=1; shift; fi
    if [[ "$quiet" -eq 1 ]]; then
        apt-get install -y -qq "$@" >>"$LOG_FILE" 2>&1 || die "apt-get install sikertelen: $*"
    else
        apt-get install -y "$@" >>"$LOG_FILE" 2>&1 || die "apt-get install sikertelen: $*"
    fi
}

apt_installed() {
    dpkg -s "$1" >/dev/null 2>&1
}

gen_secret() {
    local len="${1:-32}"
    openssl rand -hex "$(( (len + 1) / 2 ))" | cut -c "1-$len"
}

gen_password() {
    local len="${1:-24}"
    # URL/INI/Shell safe alphabet (no quotes, no backslash, no whitespace)
    openssl rand -base64 48 | tr -dc 'A-Za-z0-9' | cut -c "1-$len"
}

# configure_redis_auth sets up a generated Redis password (bound to localhost),
# persists it in /etc/dokypanel/redis.env and exports REDIS_PASS / REDIS_CHANGED.
configure_redis_auth() {
    local redis_conf="/etc/redis/redis.conf"
    local redis_pass="" current="" changed=0
    if [[ -f "$CONF_DIR/redis.env" ]]; then
        # shellcheck disable=SC1091
        source "$CONF_DIR/redis.env"
        redis_pass="${REDIS_PASS:-}"
    fi
    if [[ -z "$redis_pass" ]]; then
        redis_pass="$(gen_password 32)"
        write_conf "$CONF_DIR/redis.env" 0600 root:root <<EOF
REDIS_PASS=${redis_pass}
EOF
    fi
    if [[ -f "$redis_conf" ]]; then
        if grep -qE '^#?\s*bind 127\.0\.0\.1' "$redis_conf"; then
            sed -i -E 's/^#?\s*bind .*/bind 127.0.0.1 -::1/' "$redis_conf"
        fi
        sed -i -E 's/^#?\s*protected-mode .*/protected-mode yes/' "$redis_conf"
        current="$(sed -nE 's/^[[:space:]]*requirepass[[:space:]]+([^[:space:]]+).*/\1/p' "$redis_conf" | tail -n1)"
        if [[ "$current" != "$redis_pass" ]]; then
            sed -i -E '/^[[:space:]]*#?[[:space:]]*requirepass[[:space:]]/d' "$redis_conf"
            printf '\nrequirepass %s\n' "$redis_pass" >>"$redis_conf"
            chown redis:redis "$redis_conf" 2>/dev/null || true
            chmod 0640 "$redis_conf" 2>/dev/null || true
            changed=1
        fi
    fi
    REDIS_PASS="$redis_pass"
    # A hívó (stack.sh / panel.sh) olvassa; a shellcheck külön fájlban nem látja.
    # shellcheck disable=SC2034
    REDIS_CHANGED="$changed"
}

# configure_fail2ban_hardening writes the shared fail2ban base configuration:
# incremental bans and the recidive jail that catches repeat offenders.
configure_fail2ban_hardening() {
    install -d -m 0755 /etc/fail2ban/jail.d
    touch /var/log/fail2ban.log
    chmod 0640 /var/log/fail2ban.log 2>/dev/null || true
    write_conf /etc/fail2ban/jail.d/dokypanel.conf 0644 root:root <<'EOF'
[DEFAULT]
banaction = iptables-multiport
banaction_allports = iptables-allports
backend = systemd
ignoreip = 127.0.0.1/8 ::1
bantime = 1h
bantime.increment = true
bantime.factor = 2
bantime.maxtime = 1w
findtime = 10m
maxretry = 5

[sshd]
enabled = true

[recidive]
enabled = true
filter = recidive
backend = auto
logpath = /var/log/fail2ban.log
banaction = iptables-allports
maxretry = 3
findtime = 1d
bantime = 1w
EOF
}

# harden_llmnr disables LLMNR (UDP/TCP 5355) on a public server where local
# multicast name resolution is unnecessary and only adds attack surface.
harden_llmnr() {
    local conf_file="/etc/systemd/resolved.conf.d/dokypanel.conf" changed=0
    if [[ ! -f "$conf_file" ]] || ! grep -qE '^[[:space:]]*LLMNR=no[[:space:]]*$' "$conf_file"; then
        write_conf "$conf_file" 0644 root:root <<'EOF'
# DokyPanel – LLMNR kikapcsolása (nincs szükség helyi multicast névfeloldásra)
[Resolve]
LLMNR=no
EOF
        changed=1
    fi
    if [[ "$changed" == "1" ]] && command -v systemctl >/dev/null 2>&1 && systemctl is-active --quiet systemd-resolved 2>/dev/null; then
        systemctl restart systemd-resolved >>"$LOG_FILE" 2>&1 || warn "A systemd-resolved újraindítása sikertelen (LLMNR kikapcsolás)"
    fi
}

# ensure_php_security_baseline appends safe PHP defaults to the DokyPanel
# per-version FPM config on existing installations as well (stack stage only
# runs on fresh installs).
ensure_php_security_baseline() {
    local f version
    for f in /etc/php/*/fpm/conf.d/99-dokypanel-php.ini; do
        [[ -f "$f" ]] || continue
        if grep -q '^; DokyPanel – PHP biztonsági alapok' "$f"; then
            continue
        fi
        cat >>"$f" <<'EOF'

; DokyPanel – PHP biztonsági alapok
expose_php=Off
display_errors=Off
log_errors=On
session.use_strict_mode=1
session.use_only_cookies=1
session.cookie_httponly=1
session.cookie_samesite=Lax
EOF
        chown root:root "$f"
        chmod 0644 "$f"
        version="${f#/etc/php/}"
        version="${version%%/*}"
        if [[ -n "$version" ]] && systemctl is-active --quiet "php${version}-fpm" 2>/dev/null; then
            systemctl reload "php${version}-fpm" >>"$LOG_FILE" 2>&1 || warn "A php${version}-fpm újratöltése sikertelen a PHP biztonsági alapok után"
        fi
    done
}

ensure_dokypanel_user() {
    if ! id dokypanel >/dev/null 2>&1; then
        useradd --system --create-home --home-dir "$STATE_DIR" --shell /usr/sbin/nologin --user-group dokypanel
    fi
}

# Dedicated unprivileged system user for phpMyAdmin (isolated from the panel user).
ensure_dokypanel_pma_user() {
    if ! getent group dokypanel-pma >/dev/null 2>&1; then
        groupadd --system dokypanel-pma
    fi
    if ! id dokypanel-pma >/dev/null 2>&1; then
        useradd --system --no-create-home --home-dir /var/lib/phpmyadmin --shell /usr/sbin/nologin --gid dokypanel-pma dokypanel-pma
    fi
    if id dokypanel >/dev/null 2>&1; then
        usermod -aG dokypanel-pma dokypanel
    fi
}

install_file() {
    # install_file SRC DST MODE OWNER:GROUP
    local src="$1" dst="$2" mode="${3:-0644}" owner="${4:-root:root}"
    install -D -m "$mode" -o "${owner%%:*}" -g "${owner##*:}" "$src" "$dst"
}

write_conf() {
    # write_conf DST MODE OWNER:GROUP  (content on stdin)
    local dst="$1" mode="${2:-0644}" owner="${3:-root:root}" tmp
    mkdir -p "$(dirname "$dst")"
    tmp="$(mktemp "${dst}.dokypanel.XXXXXX")" || return 1
    if ! { cat >"$tmp" && chmod "$mode" "$tmp" && chown "$owner" "$tmp" && mv -f "$tmp" "$dst"; }; then
        rm -f "$tmp"
        return 1
    fi
}

service_restart_if_changed() {
    # service_restart_if_changed SERVICE FILE_BEFORE_HASH... (simple helper: just restart)
    systemctl restart "$1" >>"$LOG_FILE" 2>&1 || warn "Nem sikerült újraindítani: $1"
}
