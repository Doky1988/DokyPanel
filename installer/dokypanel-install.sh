#!/usr/bin/env bash
# DokyPanel installer – Debian 13 (trixie)
# Usage: dokypanel-install.sh [--config FILE] [--stage STAGE]
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
export REPO_DIR="$(cd "$SCRIPT_DIR/.." && pwd)"
export INSTALLER_DIR="$SCRIPT_DIR"

CONFIG_FILE="/etc/dokypanel/install.conf"
STAGE="all"
NO_CONFIG=0

usage() {
    cat <<'EOF'
DokyPanel installer

Options:
  --config FILE    Configuration file (default: /etc/dokypanel/install.conf)
  --no-config      Use built-in defaults and detected values only
  --stage STAGE    Run a single stage: base, stack, agent, panel, web, mail, all (default: all)
  --help           Show this help

Stages:
  base    Base OS hardening: timezone, swap, sysctl, unattended-upgrades, fail2ban, ufw
  stack   PHP 8.4/8.5 (sury) and the service stack: Apache, BIND, MariaDB, ProFTPD,
          Postfix, Dovecot, Rspamd, ClamAV, Redis, Roundcube, certbot
  agent   Build and install the DokyPanel agent (Go) as a systemd service
  panel   Deploy the DokyPanel web application (Laravel), database, PHP-FPM pool, cron
  web     Apache vhost for the panel and the Let's Encrypt certificate
  mail    Postfix, Dovecot, Rspamd, ClamAV, Roundcube webmail, mail certificate, firewall

The installer is idempotent: stages can be re-run safely.
EOF
}

while [[ $# -gt 0 ]]; do
    case "$1" in
        --config) CONFIG_FILE="$2"; shift 2 ;;
        --config=*) CONFIG_FILE="${1#*=}"; shift ;;
        --no-config) NO_CONFIG=1; shift ;;
        --stage) STAGE="$2"; shift 2 ;;
        --stage=*) STAGE="${1#*=}"; shift ;;
        --help|-h) usage; exit 0 ;;
        *) echo "Unknown option: $1" >&2; usage >&2; exit 2 ;;
    esac
done

# shellcheck source=lib/common.sh
source "$SCRIPT_DIR/lib/common.sh"

if [[ "$NO_CONFIG" -eq 0 && -f "$CONFIG_FILE" ]]; then
    # shellcheck disable=SC1090
    source "$CONFIG_FILE"
fi

# Optional interactive prompt: the initial admin e-mail address (fresh installs only).
if [[ -z "${ADMIN_EMAIL:-}" && -t 0 ]]; then
    read -r -p "Kezdeti admin e-mail cím [admin@${PANEL_HOST:-panel.example.com}] (Enter = alapértelmezett): " _admin_email || true
    [[ -n "${_admin_email:-}" ]] && ADMIN_EMAIL="$_admin_email"
fi

apply_defaults

case "$STAGE" in
    all) STAGES="base stack agent panel web mail" ;;
    base|stack|agent|panel|web|mail) STAGES="$STAGE" ;;
    *) die "Ismeretlen szakasz: $STAGE" ;;
esac

require_root
ensure_layout

log "DokyPanel telepítő – szakasz(ok): $STAGES"
log "Konfiguráció: $CONFIG_FILE (ha létezik) · Panel hoszt: $PANEL_HOST · Szerver hoszt: $SERVER_HOSTNAME"

for step in $STAGES; do
    log "=== $step ==="
    # shellcheck disable=SC1090
    source "$INSTALLER_DIR/lib/$step.sh"
    "stage_$step"
done

log "Kész."
