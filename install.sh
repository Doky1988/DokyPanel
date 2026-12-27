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

install -d -m 0750 /var/log/dokypanel

if ! command -v git >/dev/null 2>&1 || ! command -v curl >/dev/null 2>&1; then
    echo "  Előkészítés: szükséges csomagok telepítése…"
    if ! {
        export DEBIAN_FRONTEND=noninteractive
        apt-get update -qq
        apt-get install -y -qq git ca-certificates curl
    } >>"$BOOTSTRAP_LOG" 2>&1; then
        echo "Hiba: a szükséges csomagok (git, curl) telepítése sikertelen. Részletek: $BOOTSTRAP_LOG" >&2
        exit 1
    fi
fi

echo "  Legfrissebb kiadás keresése…"
TAG="$(git ls-remote --tags --refs "$REPO_URL" 'v*' 2>/dev/null | awk '{print $2}' | sed 's#refs/tags/##' | grep -E '^v[0-9]+\.[0-9]+\.[0-9]+$' | sort -V | tail -n 1 || true)"
if [[ -n "$TAG" ]]; then
    REF="$TAG"
else
    REF="main"
fi

echo "  DokyPanel ${REF} letöltése…"
rm -rf "${REPO_DIR}.new"
install -d -m 0755 /opt/dokypanel
if ! git -c advice.detachedHead=false clone --quiet --depth 1 --branch "$REF" "$REPO_URL" "${REPO_DIR}.new"; then
    echo "Hiba: a DokyPanel forrásának letöltése sikertelen (hálózat vagy GitHub)." >&2
    exit 1
fi
rm -rf "$REPO_DIR"
mv "${REPO_DIR}.new" "$REPO_DIR"
chown -R root:root "$REPO_DIR"

for arg in "$@"; do
    if [[ "$arg" == "--no-color" ]]; then
        export DOKYPANEL_NO_COLOR=1
    fi
done

# shellcheck source=installer/lib/common.sh
source "$REPO_DIR/installer/lib/common.sh"

BANNER_VERSION=""
if [[ -f "$REPO_DIR/panel/config/dokypanel.php" ]]; then
    BANNER_VERSION="$(sed -nE "s/.*'version'[[:space:]]*=>[[:space:]]*'([^']+)'.*/\1/p" "$REPO_DIR/panel/config/dokypanel.php" | head -n 1)"
fi
dokypanel_banner "$BANNER_VERSION"
export DOKYPANEL_BANNER_SHOWN=1

exec "$REPO_DIR/installer/dokypanel-install.sh" "$@"
