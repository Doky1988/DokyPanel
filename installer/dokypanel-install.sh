#!/usr/bin/env bash
# DokyPanel installer – Debian 13 (trixie)
# Usage: dokypanel-install.sh [--config FILE] [--stage STAGE]
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_DIR="$(cd "$SCRIPT_DIR/.." && pwd)"
export REPO_DIR
export INSTALLER_DIR="$SCRIPT_DIR"

CONFIG_FILE="/etc/dokypanel/install.conf"
STAGE="all"
NO_CONFIG=0
NON_INTERACTIVE=0
ASSUME_YES=0
CLI_SKIP_ACME=0

usage() {
    cat <<'EOF'
DokyPanel installer – Debian 13 (trixie)

Options:
  --config FILE      Configuration file (default: /etc/dokypanel/install.conf)
  --no-config        Do not read a configuration file
  --stage STAGE      Run a single stage: base, stack, agent, panel, web, mail, all (default: all)
  --non-interactive  Never ask questions (PANEL_HOST must come from the config file or environment)
  --yes, -y          Skip the confirmation summary (automation)
  --verbose, -v      Stream command output to the console as well (still written to the log)
  --no-color         Disable colored output (NO_COLOR=1 is also respected)
  --skip-acme        Do not request Let's Encrypt certificates; use self-signed certificates
                     (for testing or when DNS does not point to the server yet)
  --help             Show this help

Stages:
  base    Base OS hardening: timezone, swap, sysctl, unattended-upgrades, fail2ban, ufw,
          backup directory and the daily backup systemd timer
  stack   PHP 8.4/8.5 (sury) and the service stack: Apache, BIND, MariaDB, ProFTPD,
          Postfix, Dovecot, Rspamd, ClamAV, Redis, Roundcube, certbot
  agent   Build and install the DokyPanel agent (Go) as a systemd service
  panel   Deploy the DokyPanel web application (Laravel), database, PHP-FPM pool, cron
  web     Apache vhost for the panel and its TLS certificate
  mail    Postfix, Dovecot, Rspamd, ClamAV, Roundcube webmail, mail certificate, firewall

Configuration file variables (all optional):
  PANEL_HOST           hostname of the panel (e.g. panel.example.com) – required
  SERVER_HOSTNAME      FQDN of the server (default: detected hostname)
  ADMIN_EMAIL          initial admin e-mail address (default: admin@<SERVER_HOSTNAME>)
  ADMIN_NAME           display name of the admin (default: Admin)
  TIMEZONE             server timezone (default: Europe/Budapest)
  PHP_VERSIONS         PHP versions to install (default: "8.4 8.5")
  DEFAULT_PHP          default PHP CLI version (default: 8.4)
  LETSENCRYPT_EMAIL    e-mail for Let's Encrypt expiry notices (optional)
  SWAP_SIZE_MB         swap file size in MB, 0 disables (default: 2048)
  SKIP_ACME            yes = self-signed certificates only (default: no)

The installer is idempotent: stages can be re-run safely and never overwrite existing
panel users, passwords or data. Without a config file the installer asks for the
panel hostname, server hostname and admin e-mail interactively.
EOF
}

while [[ $# -gt 0 ]]; do
    case "$1" in
        --config) CONFIG_FILE="$2"; shift 2 ;;
        --config=*) CONFIG_FILE="${1#*=}"; shift ;;
        --no-config) NO_CONFIG=1; shift ;;
        --stage) STAGE="$2"; shift 2 ;;
        --stage=*) STAGE="${1#*=}"; shift ;;
        --non-interactive) NON_INTERACTIVE=1; shift ;;
        --yes|-y) ASSUME_YES=1; shift ;;
        --verbose|-v) export DOKYPANEL_VERBOSE=1; shift ;;
        --no-color) export DOKYPANEL_NO_COLOR=1; shift ;;
        --skip-acme) CLI_SKIP_ACME=1; shift ;;
        --help|-h) usage; exit 0 ;;
        *) echo "Unknown option: $1" >&2; usage >&2; exit 2 ;;
    esac
done

# shellcheck source=lib/common.sh
source "$SCRIPT_DIR/lib/common.sh"

if [[ "${DOKYPANEL_BANNER_SHOWN:-0}" != "1" ]]; then
    BANNER_VERSION=""
    if [[ -f "$REPO_DIR/panel/config/dokypanel.php" ]]; then
        BANNER_VERSION="$(sed -nE "s/.*'version'[[:space:]]*=>[[:space:]]*'([^']+)'.*/\1/p" "$REPO_DIR/panel/config/dokypanel.php" | head -n 1)"
    fi
    dokypanel_banner "$BANNER_VERSION"
fi

if [[ "$NO_CONFIG" -eq 0 && -f "$CONFIG_FILE" ]]; then
    # shellcheck disable=SC1090
    source "$CONFIG_FILE"
fi
[[ "$CLI_SKIP_ACME" -eq 1 ]] && SKIP_ACME="yes"

# ---------- interactive questions (only when running in a terminal) ----------
if [[ -t 0 && "$NON_INTERACTIVE" -eq 0 ]]; then
    if [[ -z "${PANEL_HOST:-}" ]]; then
        echo
        printf '  %sNéhány adat kell a telepítéshez.%s\n' "${C_BOLD}" "${C_RESET}"
        printf '  %sA válaszok erre a szerverre vonatkoznak.%s\n' "${C_DIM}" "${C_RESET}"
        while true; do
            read -r -p "  A panel hosztneve (pl. panel.example.com): " _panel_host || { echo; die "A telepítés megszakítva."; }
            _panel_host="$(printf '%s' "$_panel_host" | tr -d '[:space:]')"
            if [[ "$_panel_host" =~ ^[a-zA-Z0-9]([a-zA-Z0-9.-]*[a-zA-Z0-9])?\.[a-zA-Z]{2,}$ ]]; then
                PANEL_HOST="$_panel_host"
                break
            fi
            printf '  %sÉrvényes hosztnevet adj meg (pl. panel.example.com).%s\n' "$C_YELLOW" "$C_RESET" >&2
        done
    fi
    if [[ -z "${SERVER_HOSTNAME:-}" ]]; then
        _detected="$(hostname -f 2>/dev/null || hostname)"
        while true; do
            read -r -p "  A szerver hosztneve [${_detected}]: " _server_host || { echo; die "A telepítés megszakítva."; }
            _server_host="$(printf '%s' "${_server_host:-$_detected}" | tr -d '[:space:]')"
            [[ -z "$_server_host" ]] && _server_host="$_detected"
            if [[ "$_server_host" == *.* && "$_server_host" =~ ^[A-Za-z0-9]([A-Za-z0-9.-]*[A-Za-z0-9])?$ ]]; then
                SERVER_HOSTNAME="$_server_host"
                break
            fi
            printf '  %sÉrvényes hosztnevet adj meg (pl. server.example.com).%s\n' "$C_YELLOW" "$C_RESET" >&2
        done
    fi
    if [[ -z "${ADMIN_EMAIL:-}" ]]; then
        while true; do
            read -r -p "  Kezdeti admin e-mail cím [admin@${SERVER_HOSTNAME}]: " _admin_mail || { echo; die "A telepítés megszakítva."; }
            _admin_mail="$(printf '%s' "${_admin_mail:-admin@${SERVER_HOSTNAME}}" | tr -d '[:space:]')"
            [[ -z "$_admin_mail" ]] && _admin_mail="admin@${SERVER_HOSTNAME}"
            if [[ "$_admin_mail" =~ ^[^@[:space:]]+@[^@[:space:]]+\.[^@[:space:]]+$ ]]; then
                ADMIN_EMAIL="$_admin_mail"
                break
            fi
            printf '  %sÉrvényes e-mail címet adj meg.%s\n' "$C_YELLOW" "$C_RESET" >&2
        done
    fi
    echo
fi

apply_defaults

# ---------- validation of the essential settings ----------
[[ -n "${PANEL_HOST:-}" ]] || die "A PANEL_HOST nincs megadva. Add meg az install.conf fájlban (pl. PANEL_HOST=panel.example.com), interaktívan, vagy futtasd terminálból a telepítőt."
[[ "$PANEL_HOST" =~ ^[a-zA-Z0-9]([a-zA-Z0-9.-]*[a-zA-Z0-9])?\.[a-zA-Z]{2,}$ ]] || die "A PANEL_HOST nem érvényes hosztnév: ${PANEL_HOST}"
[[ "$SERVER_HOSTNAME" == *.* ]] || die "A SERVER_HOSTNAME nem teljes hosztnév (FQDN): ${SERVER_HOSTNAME}"
[[ "$ADMIN_EMAIL" == *@*.* ]] || die "Az ADMIN_EMAIL nem érvényes e-mail cím: ${ADMIN_EMAIL}"

case "$STAGE" in
    all) STAGES="base stack agent panel web mail" ;;
    base|stack|agent|panel|web|mail) STAGES="$STAGE" ;;
    *) die "Ismeretlen szakasz: $STAGE" ;;
esac

# ---------- summary + confirmation ----------
if [[ -t 0 && "$NON_INTERACTIVE" -eq 0 && "$ASSUME_YES" -eq 0 ]]; then
    echo
    printf '  %sTelepítési összegzés%s\n' "${C_BOLD}${C_CYAN}" "${C_RESET}"
    printf '    Panel hoszt:      %s\n' "$PANEL_HOST"
    printf '    Szerver hosztnév: %s\n' "$SERVER_HOSTNAME"
    printf '    Admin e-mail:     %s\n' "$ADMIN_EMAIL"
    printf '    Időzóna:          %s\n' "$TIMEZONE"
    printf '    PHP verziók:      %s (alapértelmezett: %s)\n' "$PHP_VERSIONS" "$DEFAULT_PHP"
    if [[ "$SKIP_ACME" == "yes" ]]; then
        printf '    Tanúsítvány:      önaláírt (ACME kihagyva)\n'
    else
        printf "    Tanúsítvány:      Let's Encrypt (ha a DNS már erre a szerverre mutat)\n"
    fi
    printf '    Szakaszok:        %s\n' "$STAGES"
    echo
    read -r -p "  Indulhat a telepítés? [I/n] " _confirm || { echo; die "A telepítés megszakítva."; }
    case "${_confirm,,}" in
        n|nem|no)
            echo "  A telepítés megszakítva."
            exit 0
            ;;
    esac
    echo
fi

require_root
ensure_layout

# A későbbi panel-önfrissítéshez (és az installer újrafuttatásához) mentsük el a
# telepítési beállításokat, ha még nincs ilyen fájl.
if [[ ! -f "$CONFIG_FILE" ]]; then
    write_conf "$CONFIG_FILE" 0600 root:root <<EOF
# DokyPanel telepítési beállítások (a telepítő hozta létre)
PANEL_HOST=${PANEL_HOST}
SERVER_HOSTNAME=${SERVER_HOSTNAME}
ADMIN_NAME=${ADMIN_NAME}
ADMIN_EMAIL=${ADMIN_EMAIL}
TIMEZONE=${TIMEZONE}
PHP_VERSIONS="${PHP_VERSIONS}"
DEFAULT_PHP=${DEFAULT_PHP}
LETSENCRYPT_EMAIL=${LETSENCRYPT_EMAIL}
SWAP_SIZE_MB=${SWAP_SIZE_MB}
EOF
fi

# ---------- preflight checks ----------
PTR_CHECKED=0
PREFLIGHT_PUB_IP=""

# check_ptr_record looks up the real DNS PTR via dig (ignoring /etc/hosts,
# unlike getent hosts) and warns when it differs from SERVER_HOSTNAME.
check_ptr_record() {
    local pub_ip="${1:-}" ptr="" expected=""
    [[ -n "$pub_ip" ]] || return 0
    if ! command -v dig >/dev/null 2>&1; then
        return 0
    fi
    ptr="$(dig +short -x "$pub_ip" 2>/dev/null | sed -E 's/\.$//' | head -n1 | tr '[:upper:]' '[:lower:]' || true)"
    expected="${SERVER_HOSTNAME,,}"
    expected="${expected%.}"
    if [[ -n "$ptr" && "$ptr" != "$expected" ]]; then
        warn "A PTR rekord (${ptr}) eltér a szerver hosztnevétől (${SERVER_HOSTNAME}). A levelezés kézbesítéséhez a PTR-nek egyeznie kell – a tárhelyszolgáltatónál állítható be."
    fi
    PTR_CHECKED=1
}

preflight() {
    if [[ -r /etc/os-release ]]; then
        # shellcheck disable=SC1091
        . /etc/os-release
        if [[ "${ID:-}" != "debian" || "${VERSION_CODENAME:-}" != "trixie" ]]; then
            warn "Ez a telepítő Debian 13 (trixie) rendszerre készült; észlelt rendszer: ${PRETTY_NAME:-ismeretlen}. A folytatás nem támogatott."
        fi
    fi
    case "$(uname -m)" in
        x86_64|aarch64|arm64) ;;
        *) warn "Nem tesztelt architektúra: $(uname -m)" ;;
    esac
    if ! getent hosts deb.debian.org >/dev/null 2>&1; then
        die "Nincs internet-elérés vagy a DNS nem működik (deb.debian.org nem oldódik fel)."
    fi

    local pub_ip="" mail_host="mail.${SERVER_HOSTNAME}"
    pub_ip="$(ip -4 route get 1.1.1.1 2>/dev/null | awk '{for(i=1;i<=NF;i++) if($i=="src"){print $(i+1); exit}}' || true)"
    local h ips
    for h in "$PANEL_HOST" "$mail_host"; do
        ips="$(getent ahostsv4 "$h" 2>/dev/null | awk '{print $1}' | sort -u | tr '\n' ' ' || true)"
        if [[ -z "$ips" ]]; then
            warn "A(z) ${h} még nem oldódik fel (nincs A rekord). Let's Encrypt helyett önaláírt tanúsítvány készül; a DNS beállítása után a tanúsítvány a panelről vagy a megfelelő szakasz újrafuttatásával igényelhető."
        elif [[ -n "$pub_ip" && "$ips" != *"$pub_ip"* ]]; then
            warn "A(z) ${h} nem erre a szerverre mutat (${ips% }, szerver IPv4: ${pub_ip}). A Let's Encrypt igénylés emiatt nem fog sikerülni – önaláírt tanúsítvánnyal folytatjuk."
        fi
    done
    PREFLIGHT_PUB_IP="$pub_ip"
    if [[ -n "$pub_ip" ]]; then
        if command -v dig >/dev/null 2>&1; then
            check_ptr_record "$pub_ip"
        else
            log "PTR ellenőrzés: a dig még nincs telepítve, az ellenőrzés a base szakasz után történik."
        fi
    fi
    log "Előellenőrzés: panel=${PANEL_HOST} · szerver=${SERVER_HOSTNAME} · IPv4=${pub_ip:-ismeretlen} · ACME=${SKIP_ACME}"
}
preflight

log "DokyPanel telepítő – szakasz(ok): $STAGES"
log "Konfiguráció: $CONFIG_FILE (ha létezik) · Panel hoszt: $PANEL_HOST · Szerver hoszt: $SERVER_HOSTNAME"

stage_label() {
    case "$1" in
        base) echo "Alaprendszer és biztonsági alapok" ;;
        stack) echo "Szolgáltatások (PHP, Apache, DNS, adatbázis, levelezés)" ;;
        agent) echo "DokyPanel agent" ;;
        panel) echo "DokyPanel panel" ;;
        web) echo "Webszerver és tanúsítvány" ;;
        mail) echo "Levelezés és webmail" ;;
        *) echo "$1" ;;
    esac
}

print_finish_summary() {
    local version=""
    if [[ -f "$REPO_DIR/panel/config/dokypanel.php" ]]; then
        version="$(sed -nE "s/.*'version'[[:space:]]*=>[[:space:]]*'([^']+)'.*/\1/p" "$REPO_DIR/panel/config/dokypanel.php" | head -n 1)"
    fi

    echo
    printf '  %s────────────────────────────────────────────────────────────%s\n' "$C_GREEN" "$C_RESET"
    printf '  %s✓ DokyPanel telepítés kész%s\n' "${C_BOLD}${C_GREEN}" "$C_RESET"
    printf '  Panel:  %shttps://%s%s\n' "$C_BOLD" "$PANEL_HOST" "$C_RESET"
    printf '  Admin:  %s\n' "$ADMIN_EMAIL"
    if [[ -f "$CONF_DIR/credentials.txt" ]]; then
        printf '  Jelszó: %s (csak root olvashatja)\n' "$CONF_DIR/credentials.txt"
    else
        printf '  Felhasználó: a meglévő admin fiók beállításai megmaradtak\n'
    fi
    if [[ -n "$version" ]]; then
        printf '  Verzió: v%s\n' "$version"
    fi
    printf '  Napló:  %s\n' "$LOG_FILE"
    if [[ ${#WARNINGS[@]} -gt 0 ]]; then
        echo
        printf '  %sFigyelmeztetések:%s\n' "$C_YELLOW" "$C_RESET"
        local w
        for w in "${WARNINGS[@]}"; do
            printf '   %s! %s%s\n' "$C_YELLOW" "$w" "$C_RESET"
        done
    fi
    echo
    printf '  %sKövetkező lépések:%s\n' "$C_BOLD" "$C_RESET"
    printf '   1. Nyisd meg: https://%s\n' "$PANEL_HOST"
    printf '   2. Jelentkezz be az admin e-mail címmel, majd kapcsold be a 2FA-t.\n'
    printf '   3. Ellenőrizd a Rendszerállapot oldalt és a tanúsítványokat.\n'
    printf '  %s────────────────────────────────────────────────────────────%s\n' "$C_GREEN" "$C_RESET"
}

read -r -a _stage_array <<< "$STAGES"
_stage_count="${#_stage_array[@]}"
_stage_index=0
for step in "${_stage_array[@]}"; do
    _stage_index=$((_stage_index + 1))
    _stage_title="$(stage_label "$step")"
    printf '\n%s[%d/%d]%s %s%s%s\n' "${C_BOLD}${C_CYAN}" "$_stage_index" "$_stage_count" "$C_RESET" "$C_BOLD" "$_stage_title" "$C_RESET"
    printf '[%s] === %s ===\n' "$(_ts)" "$step" >>"$LOG_FILE"
    _stage_started="$(date +%s)"
    # shellcheck disable=SC1090
    source "$INSTALLER_DIR/lib/$step.sh"
    "stage_$step"
    if [[ "$step" == "base" && "$PTR_CHECKED" -eq 0 && -n "${PREFLIGHT_PUB_IP:-}" ]]; then
        check_ptr_record "$PREFLIGHT_PUB_IP"
    fi
    _stage_elapsed=$(( $(date +%s) - _stage_started ))
    printf '  %s✓%s %s kész (%ds)\n' "$C_GREEN" "$C_RESET" "$_stage_title" "$_stage_elapsed"
done

printf '[%s] Kész.\n' "$(_ts)" >>"$LOG_FILE"
print_finish_summary

if [[ "$SKIP_ACME" == "yes" ]]; then
    printf '  %sFIGYELEM: a telepítés --skip-acme / SKIP_ACME=yes beállítással futott, önaláírt tanúsítványokkal.%s\n' "$C_YELLOW" "$C_RESET"
fi
