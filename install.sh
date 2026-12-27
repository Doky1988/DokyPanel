#!/usr/bin/env bash
# DokyPanel nyilvános telepítő – a legfrissebb GitHub kiadást tölti le és futtatja a telepítőt.
# Használat: sudo bash install.sh [az installer további opciói]
set -euo pipefail

REPO_URL="https://github.com/Doky1988/DokyPanel.git"
REPO_DIR="/opt/dokypanel/repo"

if [[ "$(id -u)" -ne 0 ]]; then
    echo "A DokyPanel telepítőjét root jogosultsággal kell futtatni (sudo bash install.sh)." >&2
    exit 1
fi

if ! command -v git >/dev/null 2>&1 || ! command -v curl >/dev/null 2>&1; then
    export DEBIAN_FRONTEND=noninteractive
    apt-get update -qq
    apt-get install -y -qq git ca-certificates curl
fi

TAG="$(git ls-remote --tags --refs "$REPO_URL" 'v*' 2>/dev/null | awk '{print $2}' | sed 's#refs/tags/##' | grep -E '^v[0-9]+\.[0-9]+\.[0-9]+$' | sort -V | tail -n 1 || true)"
if [[ -n "$TAG" ]]; then
    REF="$TAG"
else
    REF="main"
fi

echo "DokyPanel telepítés előkészítése (${REF})..."
rm -rf "${REPO_DIR}.new"
install -d -m 0755 /opt/dokypanel
git -c advice.detachedHead=false clone --depth 1 --branch "$REF" "$REPO_URL" "${REPO_DIR}.new"
rm -rf "$REPO_DIR"
mv "${REPO_DIR}.new" "$REPO_DIR"
chown -R root:root "$REPO_DIR"

exec "$REPO_DIR/installer/dokypanel-install.sh" "$@"
