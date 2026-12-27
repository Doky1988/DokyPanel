#!/usr/bin/env bash
# DokyPanel nyilvános telepítő – a legfrissebb GitHub kiadást tölti le és futtatja a telepítőt.
# Használat: sudo bash install.sh [az installer további opciói]
set -euo pipefail

REPO_URL="https://github.com/Doky1988/DokyPanel.git"
REPO_DIR="/opt/dokypanel/repo"
BOOTSTRAP_LOG="/var/log/dokypanel/bootstrap.log"

if [[ "$(id -u)" -ne 0 ]]; then
    echo "A DokyPanel telepítőjét root jogosultsággal kell futtatni (sudo bash install.sh)." >&2
    exit 1
fi

for arg in "$@"; do
    if [[ "$arg" == "--no-color" ]]; then
        export DOKYPANEL_NO_COLOR=1
    fi
done

if [[ -t 1 && -z "${NO_COLOR:-}" && "${DOKYPANEL_NO_COLOR:-0}" != "1" ]]; then
    B_RESET=$'\033[0m'
    if [[ "${COLORTERM:-}" == "truecolor" || "${COLORTERM:-}" == "24bit" ]]; then
        B_TEAL=$'\033[38;2;45;212;191m'   # #2dd4bf
        B_LIGHT=$'\033[38;2;203;213;225m' # #cbd5e1
        B_RED=$'\033[38;2;248;113;113m'   # #f87171
    else
        B_TEAL=$'\033[38;5;43m'
        B_LIGHT=$'\033[38;5;252m'
        B_RED=$'\033[38;5;203m'
    fi
else
    B_RESET=""
    B_TEAL=""
    B_LIGHT=""
    B_RED=""
fi

msg() { printf '  %s·%s %s%s%s\n' "$B_TEAL" "$B_RESET" "$B_LIGHT" "$*" "$B_RESET"; }
err() { printf '  %s✗ %s%s\n' "$B_RED" "$*" "$B_RESET" >&2; }

install -d -m 0750 /var/log/dokypanel

if ! command -v git >/dev/null 2>&1 || ! command -v curl >/dev/null 2>&1 || ! command -v dig >/dev/null 2>&1; then
    msg "Előkészítés: szükséges csomagok telepítése…"
    if ! {
        export DEBIAN_FRONTEND=noninteractive
        apt-get update -qq
        apt-get install -y -qq git ca-certificates curl dnsutils
    } >>"$BOOTSTRAP_LOG" 2>&1; then
        err "A szükséges csomagok (git, curl, dnsutils) telepítése sikertelen. Részletek: $BOOTSTRAP_LOG"
        exit 1
    fi
fi

msg "Legfrissebb kiadás keresése…"
TAG="$(git ls-remote --tags --refs "$REPO_URL" 'v*' 2>/dev/null | awk '{print $2}' | sed 's#refs/tags/##' | grep -E '^v[0-9]+\.[0-9]+\.[0-9]+$' | sort -V | tail -n 1 || true)"
if [[ -n "$TAG" ]]; then
    REF="$TAG"
else
    REF="main"
fi

msg "DokyPanel ${REF} letöltése…"
rm -rf "${REPO_DIR}.new"
install -d -m 0755 /opt/dokypanel
if ! git -c advice.detachedHead=false clone --quiet --depth 1 --branch "$REF" "$REPO_URL" "${REPO_DIR}.new"; then
    err "A DokyPanel forrásának letöltése sikertelen (hálózat vagy GitHub)."
    exit 1
fi
rm -rf "$REPO_DIR"
mv "${REPO_DIR}.new" "$REPO_DIR"
chown -R root:root "$REPO_DIR"

# shellcheck source=installer/lib/common.sh
source "$REPO_DIR/installer/lib/common.sh"

BANNER_VERSION=""
if [[ -f "$REPO_DIR/panel/config/dokypanel.php" ]]; then
    BANNER_VERSION="$(sed -nE "s/.*'version'[[:space:]]*=>[[:space:]]*'([^']+)'.*/\1/p" "$REPO_DIR/panel/config/dokypanel.php" | head -n 1)"
fi
dokypanel_banner "$BANNER_VERSION"
export DOKYPANEL_BANNER_SHOWN=1

exec "$REPO_DIR/installer/dokypanel-install.sh" "$@"
