#!/usr/bin/env bash
# DokyPanel nyilvános telepítő – a legfrissebb aláírt GitHub kiadást tölti le, ellenőrzi és futtatja a telepítőt.
# Használat: sudo bash install.sh [az installer további opciói]
set -euo pipefail

RELEASES_BASE="https://github.com/Doky1988/DokyPanel/releases/download"
RELEASE_PUBKEY="ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOP3qfy72EP8skZ+/4lNHbAUQvJaAFZjGoNJGpH1l3qd dokypanel-release"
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

if ! command -v git >/dev/null 2>&1 || ! command -v curl >/dev/null 2>&1 || ! command -v dig >/dev/null 2>&1 || ! command -v ssh-keygen >/dev/null 2>&1; then
    msg "Előkészítés: szükséges csomagok telepítése…"
    if ! {
        export DEBIAN_FRONTEND=noninteractive
        apt-get update -qq
        apt-get install -y -qq git ca-certificates curl dnsutils openssh-client
    } >>"$BOOTSTRAP_LOG" 2>&1; then
        err "A szükséges csomagok (git, curl, dnsutils, openssh-client) telepítése sikertelen. Részletek: $BOOTSTRAP_LOG"
        exit 1
    fi
fi

msg "Legfrissebb kiadás keresése…"
# Csak a közzétett (nem piszkozat) kiadást választjuk, amelyhez a GitHub
# szerint már tartoznak a feltöltött mellékletek.
TAG="$(curl -fsSL --max-time 30 -H 'Accept: application/vnd.github+json' \
    'https://api.github.com/repos/Doky1988/DokyPanel/releases/latest' 2>/dev/null \
    | sed -nE 's/.*"tag_name"[[:space:]]*:[[:space:]]*"([^"]+)".*/\1/p' | head -n 1 || true)"
if [[ ! "$TAG" =~ ^v[0-9]+\.[0-9]+\.[0-9]+$ ]]; then
    err "Nem található közzétett DokyPanel kiadás a GitHubon."
    exit 1
fi
VERSION="${TAG#v}"
ARCHIVE_NAME="DokyPanel-${VERSION}.tar.gz"
SHA_NAME="DokyPanel-${VERSION}.sha256"
SIG_NAME="DokyPanel-${VERSION}.sha256.sig"
RELEASE_BASE="${RELEASES_BASE}/${TAG}"

TMP_DIR="$(mktemp -d /tmp/dokypanel-bootstrap.XXXXXX)"
cleanup() {
    if [[ -n "${TMP_DIR:-}" ]]; then
        rm -rf "$TMP_DIR"
    fi
}
trap cleanup EXIT

msg "DokyPanel ${TAG} letöltése és aláírásának ellenőrzése…"
if ! curl -fsSL --max-time 300 -o "$TMP_DIR/release.tar.gz" "${RELEASE_BASE}/${ARCHIVE_NAME}"; then
    err "A DokyPanel kiadási csomag letöltése sikertelen (hálózat vagy GitHub)."
    exit 1
fi
if ! curl -fsSL --max-time 60 -o "$TMP_DIR/release.sha256" "${RELEASE_BASE}/${SHA_NAME}"; then
    err "A kiadás ellenőrzőösszege nem tölthető le."
    exit 1
fi
if ! curl -fsSL --max-time 60 -o "$TMP_DIR/release.sig" "${RELEASE_BASE}/${SIG_NAME}"; then
    err "A kiadás aláírása nem tölthető le."
    exit 1
fi

printf 'dokypanel-release %s\n' "$RELEASE_PUBKEY" >"$TMP_DIR/allowed_signers"
if ! ssh-keygen -Y verify -f "$TMP_DIR/allowed_signers" -I dokypanel-release -n dokypanel-release \
    -s "$TMP_DIR/release.sig" <"$TMP_DIR/release.sha256" >/dev/null 2>&1; then
    err "A kiadás aláírása érvénytelen – a telepítés megszakítva."
    exit 1
fi
EXPECTED_SHA="$(awk 'NF {print tolower($1); exit}' "$TMP_DIR/release.sha256")"
if [[ ! "$EXPECTED_SHA" =~ ^[0-9a-f]{64}$ ]]; then
    err "A kiadás ellenőrzőösszege érvénytelen."
    exit 1
fi
ACTUAL_SHA="$(sha256sum "$TMP_DIR/release.tar.gz" | awk '{print tolower($1)}')"
if [[ "$ACTUAL_SHA" != "$EXPECTED_SHA" ]]; then
    err "A kiadás SHA256 ellenőrzése sikertelen – a telepítés megszakítva."
    exit 1
fi

msg "DokyPanel ${TAG} kicsomagolása…"
rm -rf "${REPO_DIR}.new"
install -d -m 0755 /opt/dokypanel
install -d -m 0755 "${REPO_DIR}.new"
if ! tar -xzf "$TMP_DIR/release.tar.gz" -C "${REPO_DIR}.new" --strip-components=1 --no-same-owner; then
    err "A DokyPanel kiadási csomag kicsomagolása sikertelen."
    exit 1
fi
if [[ ! -f "${REPO_DIR}.new/panel/config/dokypanel.php" || ! -f "${REPO_DIR}.new/installer/dokypanel-install.sh" ]]; then
    err "A kiadási csomag hiányos (panel vagy telepítő nem található)."
    exit 1
fi
PACKAGE_VERSION="$(sed -nE "s/.*'version'[[:space:]]*=>[[:space:]]*'([^']+)'.*/\1/p" "${REPO_DIR}.new/panel/config/dokypanel.php" | head -n 1)"
if [[ "$PACKAGE_VERSION" != "$VERSION" ]]; then
    err "A csomag verziója (${PACKAGE_VERSION:-ismeretlen}) nem egyezik a kért verzióval (${VERSION})."
    exit 1
fi

rm -rf "$REPO_DIR"
mv "${REPO_DIR}.new" "$REPO_DIR"
chown -R root:root "$REPO_DIR"
rm -rf "$TMP_DIR"
TMP_DIR=""

# shellcheck source=installer/lib/common.sh
source "$REPO_DIR/installer/lib/common.sh"

BANNER_VERSION=""
if [[ -f "$REPO_DIR/panel/config/dokypanel.php" ]]; then
    BANNER_VERSION="$(sed -nE "s/.*'version'[[:space:]]*=>[[:space:]]*'([^']+)'.*/\1/p" "$REPO_DIR/panel/config/dokypanel.php" | head -n 1)"
fi
dokypanel_banner "$BANNER_VERSION"
export DOKYPANEL_BANNER_SHOWN=1

exec "$REPO_DIR/installer/dokypanel-install.sh" "$@"
