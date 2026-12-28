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
  --stage STAGE      Run a single stage: base, stack, agent, panel, web, mail, migrate, all (default: all)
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
  migrate Existing-installation migrations only (also run by the panel self-updater)

Configuration file variables (all optional):
  PANEL_HOST           hostname of the panel (e.g. panel.example.com) – required
  SERVER_HOSTNAME      FQDN of the server (default: detected hostname)
  ADMIN_EMAIL          initial admin e-mail address (default: admin@<SERVER_HOSTNAME>)
  ADMIN_NAME           display name of the admin (default: Admin)
  TIMEZONE             server timezone (default: Europe/Budapest)
  PHP_VERSIONS         PHP versions to install (default: "8.4 8.5")
  PHP_EXTS_EXTRA       Extra PHP extensions to install, space separated (e.g. "pgsql ssh2")
  DEFAULT_PHP          default PHP CLI version (default: 8.4)
  LETSENCRYPT_EMAIL    e-mail for Let's Encrypt expiry notices (optional)
  SWAP_SIZE_MB         swap file size in MB, "auto" = RAM-based (default: auto), 0 disables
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

INITIAL_ADMIN_EMAIL=""
INITIAL_ADMIN_PASSWORD=""
THICK_RULE="$(printf '━%.0s' {1..64})"
PREFLIGHT_PUB_IP="$(detect_public_ipv4)"
DNS_CHECKED=0

print_thick_rule() { printf '  %s%s%s\n' "${C_TEAL_L}${C_BOLD}" "$THICK_RULE" "$C_RESET"; }

print_kv() {
    local indent="$1" width="$2" label="$3" value="$4" color="${5:-$C_LIGHT}"
    local len pad
    len="$(printf '%s' "$label" | LC_ALL=C.UTF-8 wc -m | tr -d '[:space:]')"
    pad=$(( width - len ))
    (( pad < 0 )) && pad=0
    printf '%s%s%s%s' "$indent" "$C_MUTED" "$label" "$C_RESET"
    printf '%*s' "$pad" ''
    printf ' %s%s%s\n' "$color" "$value" "$C_RESET"
}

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
    if [[ -n "$PREFLIGHT_PUB_IP" ]]; then
        printf '\n  %sTelepítés előtt állítsd be a DNS A rekordokat a szerver IPv4 címére %s(%s)%s:%s\n\n' \
            "$C_LIGHT" "$C_TEAL_L" "$PREFLIGHT_PUB_IP" "$C_LIGHT" "$C_RESET"
    else
        printf '\n  %sTelepítés előtt állítsd be a DNS A rekordokat a szerver IPv4 címére:%s\n\n' "$C_LIGHT" "$C_RESET"
    fi
    printf '    %s·%s a panel elérése           %s→ pl. panel.example.com%s\n' "$C_TEAL_L" "$C_RESET" "$C_MUTED" "$C_RESET"
    printf '    %s·%s mail.<szerver hosztnév>   %s→ pl. mail.example.com%s\n' "$C_TEAL_L" "$C_RESET" "$C_MUTED" "$C_RESET"
    printf '    %s·%s <szerver hosztnév>        %s→ pl. example.com   (a PTR rekord is erre mutasson)%s\n\n' "$C_TEAL_L" "$C_RESET" "$C_MUTED" "$C_RESET"
    printf '  %sHa ezek még nem élnek, a telepítő önaláírt tanúsítvánnyal folytatja,%s\n' "$C_MUTED" "$C_RESET"
    printf "  %sa rendes Let's Encrypt tanúsítvány később a panelről újraigényelhető.%s\n" "$C_MUTED" "$C_RESET"

    _q_total=0
    [[ -z "${PANEL_HOST:-}" ]] && _q_total=$((_q_total + 1))
    [[ -z "${SERVER_HOSTNAME:-}" ]] && _q_total=$((_q_total + 1))
    [[ -z "${ADMIN_EMAIL:-}" ]] && _q_total=$((_q_total + 1))
    _q_index=0

    if [[ "$_q_total" -gt 0 ]]; then
        printf '\n'
        print_thick_rule
        printf '   %sTelepítési adatok%s\n' "${C_WHITE}${C_BOLD}" "$C_RESET"
        print_thick_rule
    fi

    if [[ -z "${PANEL_HOST:-}" ]]; then
        _q_index=$((_q_index + 1))
        printf '\n  %s%d/%d%s  %sA panel elérési címe%s\n' "${C_TEAL_L}${C_BOLD}" "$_q_index" "$_q_total" "$C_RESET" "${C_WHITE}${C_BOLD}" "$C_RESET"
        printf '       %sMilyen címen nyitod meg majd a panelt a böngészőből?%s\n' "$C_LIGHT" "$C_RESET"
        printf '       %sCsak a hosztnév kell, https:// nélkül (pl. panel.example.com)%s\n\n' "$C_MUTED" "$C_RESET"
        while true; do
            read -r -p "       ${C_TEAL_L}Panel címe:${C_RESET} " _panel_host || { echo; die "A telepítés megszakítva."; }
            _panel_host="$(printf '%s' "$_panel_host" | tr -d '[:space:]' | tr '[:upper:]' '[:lower:]')"
            _panel_host="${_panel_host#https://}"
            _panel_host="${_panel_host#http://}"
            _panel_host="${_panel_host%%/*}"
            _panel_host="${_panel_host%.}"
            if [[ "$_panel_host" =~ ^[a-z0-9]([a-z0-9.-]*[a-z0-9])?\.[a-z]{2,}$ ]]; then
                PANEL_HOST="$_panel_host"
                printf '       %s✓%s A panel elérhető lesz itt: %shttps://%s%s\n' "$C_GREEN" "$C_RESET" "$C_TEAL_L" "$PANEL_HOST" "$C_RESET"
                break
            fi
            printf '       %s! Érvényes hosztnevet adj meg (pl. panel.example.com).%s\n' "$C_YELLOW" "$C_RESET" >&2
        done
    fi

    if [[ -z "${SERVER_HOSTNAME:-}" ]]; then
        _q_index=$((_q_index + 1))
        _detected="$(hostname -f 2>/dev/null || hostname)"
        _detected="$(printf '%s' "$_detected" | tr -d '[:space:]' | tr '[:upper:]' '[:lower:]')"
        _detected="${_detected%.}"
        printf '\n  %s%d/%d%s  %sA szerver teljes hosztneve (FQDN)%s\n' "${C_TEAL_L}${C_BOLD}" "$_q_index" "$_q_total" "$C_RESET" "${C_WHITE}${C_BOLD}" "$C_RESET"
        printf '       %sEz lesz a levelezés és a tanúsítványok alapja.%s\n' "$C_LIGHT" "$C_RESET"
        printf '       %sAlapértelmezés: %s  (Enter = elfogadás)%s\n\n' "$C_MUTED" "$_detected" "$C_RESET"
        while true; do
            read -r -p "       ${C_TEAL_L}Szerver hosztneve:${C_RESET} " _server_host || { echo; die "A telepítés megszakítva."; }
            _server_host="$(printf '%s' "${_server_host:-$_detected}" | tr -d '[:space:]' | tr '[:upper:]' '[:lower:]')"
            [[ -z "$_server_host" ]] && _server_host="$_detected"
            _server_host="${_server_host%.}"
            if [[ "$_server_host" == *.* && "$_server_host" =~ ^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$ ]]; then
                SERVER_HOSTNAME="$_server_host"
                printf '       %s✓%s %s%s%s\n' "$C_GREEN" "$C_RESET" "$C_LIGHT" "$SERVER_HOSTNAME" "$C_RESET"
                break
            fi
            printf '       %s! Érvényes hosztnevet adj meg (pl. server.example.com).%s\n' "$C_YELLOW" "$C_RESET" >&2
        done
    fi

    if [[ -z "${ADMIN_EMAIL:-}" ]]; then
        _q_index=$((_q_index + 1))
        _default_mail="admin@${SERVER_HOSTNAME}"
        printf '\n  %s%d/%d%s  %sAdmin e-mail cím%s\n' "${C_TEAL_L}${C_BOLD}" "$_q_index" "$_q_total" "$C_RESET" "${C_WHITE}${C_BOLD}" "$C_RESET"
        printf '       %sEzzel lépsz be a panelre (később a Beállításokban módosítható).%s\n' "$C_LIGHT" "$C_RESET"
        printf '       %sAlapértelmezés: %s  (Enter = elfogadás)%s\n\n' "$C_MUTED" "$_default_mail" "$C_RESET"
        while true; do
            read -r -p "       ${C_TEAL_L}Admin e-mail:${C_RESET} " _admin_mail || { echo; die "A telepítés megszakítva."; }
            _admin_mail="$(printf '%s' "${_admin_mail:-$_default_mail}" | tr -d '[:space:]' | tr '[:upper:]' '[:lower:]')"
            [[ -z "$_admin_mail" ]] && _admin_mail="$_default_mail"
            if [[ "$_admin_mail" =~ ^[^@[:space:]]+@[^@[:space:]]+\.[^@[:space:]]+$ ]]; then
                ADMIN_EMAIL="$_admin_mail"
                printf '       %s✓%s %s%s%s\n' "$C_GREEN" "$C_RESET" "$C_LIGHT" "$ADMIN_EMAIL" "$C_RESET"
                break
            fi
            printf '       %s! Érvényes e-mail címet adj meg.%s\n' "$C_YELLOW" "$C_RESET" >&2
        done
    fi
fi

apply_defaults

# ---------- validation of the essential settings ----------
[[ -n "${PANEL_HOST:-}" ]] || die "A PANEL_HOST nincs megadva. Add meg az install.conf fájlban (pl. PANEL_HOST=panel.example.com), interaktívan, vagy futtasd terminálból a telepítőt."
[[ "$PANEL_HOST" =~ ^[a-zA-Z0-9]([a-zA-Z0-9.-]*[a-zA-Z0-9])?\.[a-zA-Z]{2,}$ ]] || die "A PANEL_HOST nem érvényes hosztnév: ${PANEL_HOST}"
[[ "$SERVER_HOSTNAME" == *.* ]] || die "A SERVER_HOSTNAME nem teljes hosztnév (FQDN): ${SERVER_HOSTNAME}"
[[ "$ADMIN_EMAIL" == *@*.* ]] || die "Az ADMIN_EMAIL nem érvényes e-mail cím: ${ADMIN_EMAIL}"

case "$STAGE" in
    all) STAGES="base stack agent panel web mail" ;;
    base|stack|agent|panel|web|mail|migrate) STAGES="$STAGE" ;;
    *) die "Ismeretlen szakasz: $STAGE" ;;
esac

# ---------- summary + confirmation ----------
if [[ -t 0 && "$NON_INTERACTIVE" -eq 0 && "$ASSUME_YES" -eq 0 ]]; then
    _mail_host="mail.${SERVER_HOSTNAME}"
    printf '\n'
    print_thick_rule
    printf '   %sTelepítési összegzés%s\n' "${C_WHITE}${C_BOLD}" "$C_RESET"
    print_thick_rule
    print_kv "    " 18 "Panel elérése:" "https://${PANEL_HOST}" "$C_TEAL_L"
    print_kv "    " 18 "Szerver hosztnév:" "$SERVER_HOSTNAME"
    print_kv "    " 18 "Mail hosztnév:" "$_mail_host"
    print_kv "    " 18 "Admin e-mail:" "$ADMIN_EMAIL"
    print_kv "    " 18 "Időzóna:" "$TIMEZONE"
    print_kv "    " 18 "PHP verziók:" "${PHP_VERSIONS} (alapértelmezett: ${DEFAULT_PHP})"
    if [[ "$SKIP_ACME" == "yes" ]]; then
        print_kv "    " 18 "Tanúsítvány:" "önaláírt (Let's Encrypt kihagyva)"
    else
        print_kv "    " 18 "Tanúsítvány:" "Let's Encrypt (ha a DNS már erre a szerverre mutat)"
    fi
    print_kv "    " 18 "Szakaszok:" "$STAGES"
    print_kv "    " 18 "DNS (A rekord):" "${PANEL_HOST} · ${_mail_host} · ${SERVER_HOSTNAME} → ${PREFLIGHT_PUB_IP:-ismeretlen}"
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
PHP_EXTS_EXTRA="${PHP_EXTS_EXTRA}"
DEFAULT_PHP=${DEFAULT_PHP}
LETSENCRYPT_EMAIL=${LETSENCRYPT_EMAIL}
SWAP_SIZE_MB=${SWAP_SIZE_MB}
EOF
fi

# ---------- preflight checks ----------
# A DNS-ellenőrzés kizárólag valódi DNS-t (dig) használ, soha nem a /etc/hosts-ot.
# Ha a dig a base szakasz előtt még nincs meg, jelezzük, és a base után futtatjuk le.
print_dns_check() {
    local expected="${PREFLIGHT_PUB_IP:-}" host="" resolved="" exp_ptr="" ptr="" any_warn=0 dns_unreachable=0
    local -a hosts=("$PANEL_HOST" "mail.${SERVER_HOSTNAME}" "$SERVER_HOSTNAME")
    printf '\n  %sDNS ellenőrzés%s' "${C_WHITE}${C_BOLD}" "$C_RESET"
    if [[ -n "$expected" ]]; then
        printf ' %s(elvárt IPv4: %s)%s' "$C_MUTED" "$expected" "$C_RESET"
    fi
    printf '\n\n'
    if ! command -v dig >/dev/null 2>&1; then
        for host in "${hosts[@]}"; do
            printf '    %s·%s %-20s %s→ ellenőrzés a base szakasz után%s\n' "$C_MUTED" "$C_RESET" "$host" "$C_MUTED" "$C_RESET"
        done
        if [[ -n "$expected" ]]; then
            printf '    %s·%s %-20s %s→ ellenőrzés a base szakasz után%s\n' "$C_MUTED" "$C_RESET" "PTR ${expected}" "$C_MUTED" "$C_RESET"
        fi
        printf '\n'
        return 0
    fi
    for host in "${hosts[@]}"; do
        if ! resolved="$(resolve_ipv4_a "$host")"; then
            printf '    %s·%s %-20s %s→ a nyilvános DNS nem érhető el%s\n' "$C_MUTED" "$C_RESET" "$host" "$C_MUTED" "$C_RESET"
            dns_unreachable=1
            continue
        fi
        resolved="$(printf '%s\n' "$resolved" | sort -u | tr '\n' ' ' | sed 's/[[:space:]]*$//')"
        if [[ -z "$expected" ]]; then
            if [[ -n "$resolved" ]]; then
                printf '    %s·%s %-20s %s→ %s%s\n' "$C_MUTED" "$C_RESET" "$host" "$C_MUTED" "$resolved" "$C_RESET"
            else
                printf '    %s!%s %-20s %s→ nincs A rekord%s\n' "$C_YELLOW" "$C_RESET" "$host" "$C_MUTED" "$C_RESET"
                remember_warning "A(z) ${host} nem oldódik fel (nincs A rekord)."
                any_warn=1
            fi
        elif [[ -n "$resolved" && " $resolved " == *" $expected "* ]]; then
            printf '    %s✓%s %-20s %s→ %s%s\n' "$C_GREEN" "$C_RESET" "$host" "$C_MUTED" "$resolved" "$C_RESET"
        else
            if [[ -n "$resolved" ]]; then
                printf '    %s!%s %-20s %s→ %s (elvárt: %s)%s\n' "$C_YELLOW" "$C_RESET" "$host" "$C_MUTED" "$resolved" "$expected" "$C_RESET"
                remember_warning "A(z) ${host} nem a szerver IPv4 címére mutat (${resolved}, elvárt: ${expected})."
            else
                printf '    %s!%s %-20s %s→ nincs A rekord (elvárt: %s)%s\n' "$C_YELLOW" "$C_RESET" "$host" "$C_MUTED" "$expected" "$C_RESET"
                remember_warning "A(z) ${host} nem oldódik fel (nincs A rekord, elvárt: ${expected})."
            fi
            any_warn=1
        fi
    done
    if [[ -n "$expected" ]]; then
        if ptr="$(dns_ptr_lookup "$expected")"; then
            exp_ptr="${SERVER_HOSTNAME,,}"
            exp_ptr="${exp_ptr%.}"
            if [[ -n "$ptr" && "$ptr" == "$exp_ptr" ]]; then
                printf '    %s✓%s %-20s %s→ %s%s\n' "$C_GREEN" "$C_RESET" "PTR ${expected}" "$C_MUTED" "$ptr" "$C_RESET"
            else
                printf '    %s!%s %-20s %s→ %s (elvárt: %s)%s\n' "$C_YELLOW" "$C_RESET" "PTR ${expected}" "$C_MUTED" "${ptr:-nincs}" "$exp_ptr" "$C_RESET"
                remember_warning "A PTR rekord (${ptr:-nincs}) eltér a szerver hosztnevétől (${SERVER_HOSTNAME}). A levelezés kézbesítéséhez a PTR-nek egyeznie kell – a tárhelyszolgáltatónál állítható be."
                any_warn=1
            fi
        else
            printf '    %s·%s %-20s %s→ a nyilvános DNS nem érhető el%s\n' "$C_MUTED" "$C_RESET" "PTR ${expected}" "$C_MUTED" "$C_RESET"
            dns_unreachable=1
        fi
    fi
    DNS_CHECKED=1
    if [[ "$dns_unreachable" -eq 1 ]]; then
        remember_warning "A nyilvános DNS-lekérdezés nem érhető el (1.1.1.1 / 8.8.8.8 / 9.9.9.9), ezért a DNS rekordok ellenőrzése nem sikerült."
        printf "\n    %sA nyilvános DNS-lekérdezés nem érhető el, ezért a DNS rekordokat kézzel ellenőrizd.%s\n" "$C_YELLOW" "$C_RESET"
    fi
    if [[ "$any_warn" -eq 1 ]]; then
        printf "\n    %sA hibás vagy hiányzó rekordok miatt a Let's Encrypt igénylés sikertelen lehet;%s\n" "$C_YELLOW" "$C_RESET"
        printf '    %sa telepítő önaláírt tanúsítvánnyal folytatja. A DNS javítása után a tanúsítvány%s\n' "$C_MUTED" "$C_RESET"
        printf '    %sa panelről újraigényelhető.%s\n' "$C_MUTED" "$C_RESET"
    fi
    printf '\n'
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

    if [[ -z "${PREFLIGHT_PUB_IP:-}" ]]; then
        PREFLIGHT_PUB_IP="$(detect_public_ipv4)"
    fi
    print_dns_check
    local acme_label="igen"
    [[ "$SKIP_ACME" == "yes" ]] && acme_label="kihagyva"
    log "Előellenőrzés: panel=${PANEL_HOST} · szerver=${SERVER_HOSTNAME} · IPv4=${PREFLIGHT_PUB_IP:-ismeretlen} · Let's Encrypt: ${acme_label}"
}
preflight

printf '[%s] DokyPanel telepítő – szakasz(ok): %s\n' "$(_ts)" "$STAGES" >>"$LOG_FILE"
printf '[%s] Konfiguráció: %s (ha létezik) · Panel hoszt: %s · Szerver hoszt: %s\n' "$(_ts)" "$CONFIG_FILE" "$PANEL_HOST" "$SERVER_HOSTNAME" >>"$LOG_FILE"
if [[ "$SKIP_ACME" == "yes" ]]; then
    remember_warning "A telepítés --skip-acme / SKIP_ACME=yes beállítással futott, önaláírt tanúsítványokkal."
fi

stage_label() {
    case "$1" in
        base) echo "Alaprendszer és biztonsági alapok" ;;
        stack) echo "Szolgáltatások (PHP, Apache, DNS, adatbázis, levelezés)" ;;
        agent) echo "DokyPanel agent" ;;
        panel) echo "DokyPanel (Laravel)" ;;
        web) echo "Webszerver és tanúsítvány" ;;
        mail) echo "Levelezés és webmail" ;;
        migrate) echo "Meglévő telepítés migrációi" ;;
        *) echo "$1" ;;
    esac
}

print_finish_summary() {
    local version="" os_label="" admin_password="${INITIAL_ADMIN_PASSWORD:-}"
    local admin_email="${INITIAL_ADMIN_EMAIL:-$ADMIN_EMAIL}" login_hint="a saját jelszavaddal"
    if [[ -f "$REPO_DIR/panel/config/dokypanel.php" ]]; then
        version="$(sed -nE "s/.*'version'[[:space:]]*=>[[:space:]]*'([^']+)'.*/\1/p" "$REPO_DIR/panel/config/dokypanel.php" | head -n 1)"
    fi
    os_label="$(dokypanel_os_label)"

    echo
    print_thick_rule
    printf '   %s✓%s  %sDokyPanel telepítés kész%s\n' "$C_GREEN" "$C_RESET" "${C_WHITE}${C_BOLD}" "$C_RESET"
    print_thick_rule
    echo
    print_kv "   " 8 "Panel" "https://${PANEL_HOST}" "$C_TEAL_L"
    print_kv "   " 8 "Admin" "$admin_email" "$C_WHITE"
    if [[ -n "$admin_password" ]]; then
        print_kv "   " 8 "Jelszó" "$admin_password" "${C_WHITE}${C_BOLD}"
        login_hint="a fenti jelszóval"
    else
        print_kv "   " 8 "Jelszó" "(meglévő admin fiók – a jelszó nem változott)" "$C_MUTED"
    fi
    if [[ -f "$CONF_DIR/credentials.txt" ]]; then
        print_kv "   " 8 "Mentve" "${CONF_DIR}/credentials.txt  (csak root olvashatja)" "$C_LIGHT"
    fi
    if [[ -n "$version" ]]; then
        print_kv "   " 8 "Verzió" "v${version} · ${os_label}" "$C_LIGHT"
    fi
    print_kv "   " 8 "Napló" "$LOG_FILE" "$C_LIGHT"
    if [[ ${#WARNINGS[@]} -gt 0 ]]; then
        echo
        printf '   %sFigyelmeztetések%s\n' "${C_YELLOW}${C_BOLD}" "$C_RESET"
        printf '   %s─────────────────%s\n' "$C_YELLOW" "$C_RESET"
        local w
        for w in "${WARNINGS[@]}"; do
            printf '   %s!%s %s%s%s\n' "$C_YELLOW" "$C_RESET" "$C_LIGHT" "$w" "$C_RESET"
        done
    fi
    echo
    printf '   %sKövetkező lépések%s\n' "${C_WHITE}${C_BOLD}" "$C_RESET"
    printf '   %s─────────────────%s\n' "$C_RULE" "$C_RESET"
    printf '   %s1.%s Nyisd meg a panelt: %shttps://%s%s\n' "$C_TEAL_L" "$C_RESET" "$C_TEAL_L" "$PANEL_HOST" "$C_RESET"
    printf '   %s2.%s Jelentkezz be az admin e-mail címmel és %s.\n' "$C_TEAL_L" "$C_RESET" "$login_hint"
    printf '   %s3.%s Kapcsold be a kétfaktoros hitelesítést (2FA).\n' "$C_TEAL_L" "$C_RESET"
    printf '   %s4.%s Nézd át a Rendszerállapot oldalt és a tanúsítványokat.\n' "$C_TEAL_L" "$C_RESET"
    echo
    printf '  %s%s%s\n' "$C_RULE" '────────────────────────────────────────────────────────────────' "$C_RESET"
    printf '  %sDokyPanel%s %s· Minden, amire egy szerverhez szükséged van%s\n\n' "${C_TEAL_L}${C_BOLD}" "$C_RESET" "$C_MUTED" "$C_RESET"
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
    if [[ "$step" == "base" && "$DNS_CHECKED" -eq 0 ]]; then
        print_dns_check
    fi
    _stage_elapsed=$(( $(date +%s) - _stage_started ))
    printf '  %s✓%s %s kész (%ds)\n' "$C_GREEN" "$C_RESET" "$_stage_title" "$_stage_elapsed"
done

printf '[%s] Kész.\n' "$(_ts)" >>"$LOG_FILE"
print_finish_summary
