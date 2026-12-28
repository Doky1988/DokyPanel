#!/usr/bin/env bash
# DokyPanel kiadás készítése: verzióemelés, tesztek, commit, tag, feltöltés a GitHubra.
# Használat: ./scripts/release.sh 0.19.13   (vagy v0.19.13)
set -euo pipefail

VERSION="${1:-}"
VERSION="${VERSION#v}"
if [[ ! "$VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]]; then
    echo "Használat: $0 <verzió> (pl. 0.15.1 vagy v0.15.1)" >&2
    exit 2
fi
TAG="v${VERSION}"

cd "$(dirname "${BASH_SOURCE[0]}")/.."

SIGNING_KEY="${DOKYPANEL_RELEASE_KEY:-/root/.ssh/dokypanel-release_ed25519}"
for tool in ssh-keygen sha256sum gh; do
    command -v "$tool" >/dev/null 2>&1 || {
        echo "Hiányzó eszköz a kiadás aláírásához: ${tool}" >&2
        exit 1
    }
done
if [[ ! -f "$SIGNING_KEY" ]]; then
    echo "A kiadás-aláíró kulcs nem található: ${SIGNING_KEY}" >&2
    echo "Add meg a DOKYPANEL_RELEASE_KEY környezeti változóval, vagy állítsd vissza a kulcsot." >&2
    exit 1
fi
if ! gh auth status >/dev/null 2>&1; then
    echo "A GitHub CLI (gh) nincs bejelentkezve; a kiadási mellékletek feltöltéséhez szükséges." >&2
    exit 1
fi
PUBKEY="$(ssh-keygen -y -f "$SIGNING_KEY" 2>/dev/null | awk '{print $1" "$2}')" || {
    echo "A kiadás-aláíró kulcs nem olvasható: ${SIGNING_KEY}" >&2
    exit 1
}
if ! grep -qF -- "$PUBKEY" agent/selfupdate.sh; then
    echo "A kiadás-aláíró kulcs nem egyezik az agent/selfupdate.sh-ban beépített nyilvános kulccsal." >&2
    exit 1
fi

if [[ -n "$(git status --porcelain)" ]]; then
    echo "A munkakönyvtár nem tiszta. Előbb commitolj vagy stash-elj minden változást." >&2
    exit 1
fi
BRANCH="$(git rev-parse --abbrev-ref HEAD)"
if [[ "$BRANCH" != "main" ]]; then
    echo "A kiadást a main ágról kell indítani (jelenleg: ${BRANCH})." >&2
    exit 1
fi
if git rev-parse -q --verify "refs/tags/${TAG}" >/dev/null; then
    echo "A(z) ${TAG} tag már létezik." >&2
    exit 1
fi

restore() {
    git checkout -- panel/config/dokypanel.php panel/public/sw.js README.md 2>/dev/null || true
}
trap restore ERR

sed -i -E "s/'version' => '[^']+'/'version' => '${VERSION}'/" panel/config/dokypanel.php
sed -i -E "s/const VERSION = '[^']+';/const VERSION = '${VERSION}';/" panel/public/sw.js
sed -i -E "s#(<strong>Aktuális verzió:</strong> v)[0-9]+\.[0-9]+\.[0-9]+#\1${VERSION}#" README.md

echo "Tesztek futtatása..."
if [[ ! -d panel/vendor ]] || ! command -v php8.4 >/dev/null 2>&1; then
    echo "A kiadáshoz a panel tesztek futtatásához panel/vendor és php8.4 szükséges." >&2
    exit 1
fi
(cd panel && php8.4 artisan test)
if ! command -v go >/dev/null 2>&1; then
    echo "A kiadáshoz a Go tesztek futtatásához go szükséges." >&2
    exit 1
fi
(cd agent && go test ./...)

trap - ERR
git add panel/config/dokypanel.php panel/public/sw.js README.md
git -c user.name="DokyPanel Dev" -c user.email="dev@dokypanel.local" commit -q -m "Release ${TAG}"
git -c user.name="DokyPanel Dev" -c user.email="dev@dokypanel.local" tag -a "${TAG}" -m "DokyPanel ${TAG}"

RELEASE_DIR="$(mktemp -d /tmp/dokypanel-release.XXXXXX)"
cleanup_release() {
    rm -rf "${RELEASE_DIR:-}"
}
trap cleanup_release EXIT
RELEASE_TAR="${RELEASE_DIR}/DokyPanel-${VERSION}.tar.gz"
RELEASE_SHA="${RELEASE_DIR}/DokyPanel-${VERSION}.sha256"
RELEASE_SIG="${RELEASE_SHA}.sig"
git archive --format=tar.gz --prefix="DokyPanel-${VERSION}/" -o "$RELEASE_TAR" "$TAG"
(cd "$RELEASE_DIR" && sha256sum "DokyPanel-${VERSION}.tar.gz" >"DokyPanel-${VERSION}.sha256")
ssh-keygen -Y sign -f "$SIGNING_KEY" -n dokypanel-release "$RELEASE_SHA" >/dev/null
[[ -s "$RELEASE_SIG" ]] || { echo "A kiadás aláírása sikertelen." >&2; exit 1; }

echo "Feltöltés a GitHubra..."
git push origin main
# Először piszkozatként töltjük fel a csomagokat, hogy a tag csak a teljes,
# ellenőrzött mellékletekkel együtt váljon nyilvánossá.
if ! gh release create "$TAG" "$RELEASE_TAR" "$RELEASE_SHA" "$RELEASE_SIG" \
    --draft --target main --title "DokyPanel v${VERSION}" --notes "DokyPanel v${VERSION}"; then
    trap - EXIT
    echo "A GitHub-kiadás piszkozatának feltöltése sikertelen. A kiadás nem jelent meg." >&2
    echo "A csomagok megmaradtak itt: ${RELEASE_DIR}" >&2
    exit 1
fi
ASSET_COUNT="$(gh release view "$TAG" --json assets --jq '.assets | length' 2>/dev/null || echo 0)"
if [[ "$ASSET_COUNT" != "3" ]]; then
    echo "A piszkozat nem tartalmazza mindhárom kiadási mellékletet (talált: ${ASSET_COUNT})." >&2
    exit 1
fi
if ! gh release edit "$TAG" --draft=false --latest; then
    echo "A kiadás közzététele sikertelen; a piszkozat megmaradt." >&2
    exit 1
fi
echo "Kész: ${TAG} közzétéve (aláírt kiadási csomaggal). A panelek a következő ellenőrzésnél (max. 6 óra) jelzik."
