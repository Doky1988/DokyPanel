#!/usr/bin/env bash
# Common helpers for the DokyPanel installer.

LOG_FILE="${LOG_FILE:-/var/log/dokypanel/install.log}"

apply_defaults() {
    PANEL_HOST="${PANEL_HOST:-}"
    SERVER_HOSTNAME="${SERVER_HOSTNAME:-$(hostname -f 2>/dev/null || hostname)}"
    # Optional: only used on a fresh install (no users yet). Can be changed in the panel later.
    ADMIN_EMAIL="${ADMIN_EMAIL:-admin@${SERVER_HOSTNAME}}"
    ADMIN_NAME="${ADMIN_NAME:-Admin}"
    TIMEZONE="${TIMEZONE:-Europe/Budapest}"
    PHP_VERSIONS="${PHP_VERSIONS:-8.4 8.5}"
    DEFAULT_PHP="${DEFAULT_PHP:-8.4}"
    LETSENCRYPT_EMAIL="${LETSENCRYPT_EMAIL:-}"
    SWAP_SIZE_MB="${SWAP_SIZE_MB:-2048}"
    PANEL_DIR="${PANEL_DIR:-/opt/dokypanel/panel}"
    AGENT_DIR="${AGENT_DIR:-/opt/dokypanel/agent}"
    CONF_DIR="${CONF_DIR:-/etc/dokypanel}"
    STATE_DIR="${STATE_DIR:-/var/lib/dokypanel}"
    LOG_DIR="${LOG_DIR:-/var/log/dokypanel}"
    ACME_WEBROOT="${ACME_WEBROOT:-/var/lib/acme}"
    SKIP_ACME="${SKIP_ACME:-no}"
}

# ensure_selfsigned_cert HOST – create /etc/ssl/dokypanel/<host>.{crt,key} when missing.
# Used as a fallback when Let's Encrypt is not reachable yet (DNS not pointing here) or skipped.
ensure_selfsigned_cert() {
    local host="$1" dir="/etc/ssl/dokypanel"
    install -d -m 0755 -o root -g root "$dir"
    if [[ ! -s "$dir/$host.crt" || ! -s "$dir/$host.key" ]]; then
        openssl req -x509 -nodes -newkey rsa:2048 -days 3650 -subj "/CN=${host}" \
            -addext "subjectAltName=DNS:${host}" \
            -keyout "$dir/$host.key" -out "$dir/$host.crt" >>"$LOG_FILE" 2>&1 \
            || die "Önaláírt tanúsítvány generálása sikertelen (${host})"
    fi
    chmod 0644 "$dir/$host.key" "$dir/$host.crt"
}

_ts() { date '+%Y-%m-%d %H:%M:%S'; }

log() { printf '\033[36m[%s] dokypanel:\033[0m %s\n' "$(_ts)" "$*" | tee -a "$LOG_FILE" 2>/dev/null || true; }
warn() { printf '\033[33m[%s] dokypanel WARN:\033[0m %s\n' "$(_ts)" "$*" | tee -a "$LOG_FILE" >&2 2>/dev/null || true; }
die() { printf '\033[31m[%s] dokypanel ERROR:\033[0m %s\n' "$(_ts)" "$*" | tee -a "$LOG_FILE" >&2 2>/dev/null || true; exit 1; }

require_root() {
    [[ "$(id -u)" -eq 0 ]] || die "A telepítőt rootként kell futtatni."
}

ensure_layout() {
    mkdir -p "$(dirname "$LOG_FILE")" "$CONF_DIR" "$STATE_DIR" "$LOG_DIR" /run/dokypanel "$ACME_WEBROOT" /opt/dokypanel
    chmod 0750 "$CONF_DIR" "$STATE_DIR" "$LOG_DIR"
}

# run CMD... – run a command, append its output to the log, abort on failure.
run() {
    local out
    if ! out="$("$@" 2>&1)"; then
        printf '%s\n' "$out" >>"$LOG_FILE" 2>/dev/null || true
        printf '\033[31m[%s] dokypanel ERROR:\033[0m parancs sikertelen: %s\n' "$(_ts)" "$*" >&2
        printf '%s\n' "$out" | tail -n 25 >&2
        exit 1
    fi
    if [[ -n "$out" ]]; then
        printf '%s\n' "$out" >>"$LOG_FILE" 2>/dev/null || true
    fi
}

# run_quiet CMD... – like run, but suppresses normal output.
run_quiet() {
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

ensure_dokypanel_user() {
    if ! id dokypanel >/dev/null 2>&1; then
        useradd --system --create-home --home-dir "$STATE_DIR" --shell /usr/sbin/nologin --user-group dokypanel
    fi
}

install_file() {
    # install_file SRC DST MODE OWNER:GROUP
    local src="$1" dst="$2" mode="${3:-0644}" owner="${4:-root:root}"
    install -D -m "$mode" -o "${owner%%:*}" -g "${owner##*:}" "$src" "$dst"
}

write_conf() {
    # write_conf DST MODE OWNER:GROUP  (content on stdin)
    local dst="$1" mode="${2:-0644}" owner="${3:-root:root}"
    mkdir -p "$(dirname "$dst")"
    cat >"$dst"
    chmod "$mode" "$dst"
    chown "$owner" "$dst"
}

service_restart_if_changed() {
    # service_restart_if_changed SERVICE FILE_BEFORE_HASH... (simple helper: just restart)
    systemctl restart "$1" >>"$LOG_FILE" 2>&1 || warn "Nem sikerült újraindítani: $1"
}
