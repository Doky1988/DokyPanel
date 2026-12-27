#!/usr/bin/env bash
# DokyPanel kiadás készítése: verzióemelés, tesztek, commit, tag, feltöltés a GitHubra.
# Használat: ./scripts/release.sh 0.15.1   (vagy v0.15.1)
set -euo pipefail

VERSION="${1:-}"
VERSION="${VERSION#v}"
if [[ ! "$VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]]; then
    echo "Használat: $0 <verzió> (pl. 0.15.1 vagy v0.15.1)" >&2
    exit 2
fi
TAG="v${VERSION}"

cd "$(dirname "${BASH_SOURCE[0]}")/.."
ROOT="$(pwd)"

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
sed -i -E "s/(## Jelenlegi állapot – M0–M6 kész \(v)[^)]+(\))/\1${VERSION}\2/" README.md

echo "Tesztek futtatása..."
if [[ -d panel/vendor ]] && command -v php8.4 >/dev/null 2>&1; then
    (cd panel && php8.4 artisan test)
else
    echo "FIGYELEM: a panel tesztek kimaradtak (nincs panel/vendor vagy php8.4)." >&2
fi
if command -v go >/dev/null 2>&1; then
    (cd agent && go test ./...)
else
    echo "FIGYELEM: a Go tesztek kimaradtak (nincs go)." >&2
fi

trap - ERR
git add panel/config/dokypanel.php panel/public/sw.js README.md
git -c user.name="DokyPanel Dev" -c user.email="dev@dokypanel.local" commit -q -m "Release ${TAG}"
git -c user.name="DokyPanel Dev" -c user.email="dev@dokypanel.local" tag -a "${TAG}" -m "DokyPanel ${TAG}"

echo "Feltöltés a GitHubra..."
git push origin main
git push origin "${TAG}"
echo "Kész: ${TAG} közzétéve. A panelek a következő ellenőrzésnél (max. 6 óra) jelzik."
