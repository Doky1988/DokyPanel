#!/bin/bash
# DokyPanel önfrissítő – a nyilvános GitHub kiadásból telepít, mentés + rollback mellett.
# Az agent systemd-run segítségével külön unitban indítja, hogy az agent újraindulása
# ne szakítsa meg a folyamatot.
set -Eeuo pipefail
umask 077
# systemd-run üres környezettel indít: a composer/php/git működéséhez kell a HOME.
export HOME="${HOME:-/root}"
export PATH="/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin"

ID="${1:?update id}"
TARGET="${2:?target version}"
TARGET="${TARGET#v}"
TAG="v${TARGET}"
RELEASE_BASE="https://github.com/Doky1988/DokyPanel/releases/download/${TAG}"
RELEASE_PUBKEY="ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOP3qfy72EP8skZ+/4lNHbAUQvJaAFZjGoNJGpH1l3qd dokypanel-release"
ARCHIVE_NAME="DokyPanel-${TARGET}.tar.gz"
SHA_NAME="DokyPanel-${TARGET}.sha256"
SIG_NAME="DokyPanel-${TARGET}.sha256.sig"
ARCHIVE_URL="${RELEASE_BASE}/${ARCHIVE_NAME}"

PANEL_DIR="/opt/dokypanel/panel"
AGENT_DIR="/opt/dokypanel/agent"
BACKUP_DIR="/var/backups/dokypanel"
LOG="/var/log/dokypanel/panel-update.log"
STATE="/var/lib/dokypanel/panel-update.json"
CONF="/etc/dokypanel/install.conf"
PANEL_ENV="$PANEL_DIR/.env"

mkdir -p "$BACKUP_DIR" "$(dirname "$STATE")" "$(dirname "$LOG")" /run/dokypanel
chmod 700 "$BACKUP_DIR" 2>/dev/null || true
exec >>"$LOG" 2>&1

STARTED="$(date -Iseconds)"
TMP_DIR=""
TMP_CONF=""
ROLLBACK_READY=0
ROLLED=false
BACKUP_TAR=""
DB_BACKUP=""
OLD_VERSION=""
PANEL_HOST=""
SERVER_HOSTNAME=""
FPM_POOL_DIR="/etc/php/8.4/fpm/pool.d"
FPM_BACKUP_DIR=""

log() { echo "[$(date '+%Y-%m-%d %H:%M:%S')] $*"; }

panel_maintenance() {
    local action="$1"
    if [[ -f "$PANEL_DIR/artisan" ]]; then
        (cd "$PANEL_DIR" && sudo -u dokypanel -- /usr/bin/php8.4 artisan "$action" --no-interaction) >>"$LOG" 2>&1 || true
    fi
}

write_state() {
    local running="$1" ok="$2" err="${3:-}" rolled="${4:-false}" finished="${5:-}"
    local tmp="${STATE}.tmp.$$"
    jq -n \
        --arg id "$ID" \
        --arg target "$TARGET" \
        --arg previous "$OLD_VERSION" \
        --argjson running "$running" \
        --argjson ok "$ok" \
        --arg started "$STARTED" \
        --arg finished "$finished" \
        --arg error "$err" \
        --argjson rolled_back "$rolled" \
        --arg log "$LOG" \
        --arg backup "$BACKUP_TAR" \
        --arg db_backup "$DB_BACKUP" \
        '{id:$id,target:$target,previous:$previous,running:$running,ok:$ok,started:$started,finished:$finished,error:$error,rolled_back:$rolled_back,log:$log,backup:$backup,db_backup:$db_backup}' \
        >"$tmp" && mv -f "$tmp" "$STATE"
}

read_version() {
    sed -nE "s/.*'version'[[:space:]]*=>[[:space:]]*'([^']+)'.*/\1/p" "$1" | head -n 1
}

env_value() {
    local file="$1" key="$2"
    [[ -f "$file" ]] || { echo ""; return; }
    grep -E "^${key}=" "$file" | tail -n 1 | cut -d= -f2- | tr -d "'\""
}

rollback() {
    local reason="$1"
    trap - ERR
    log "Visszaállítás: $reason"
    if [[ "$ROLLBACK_READY" == "1" && -n "$BACKUP_TAR" && -f "$BACKUP_TAR" ]]; then
        rm -rf "$PANEL_DIR" "$AGENT_DIR"
        if tar --acls --xattrs -xzf "$BACKUP_TAR" -C /opt/dokypanel; then
            if [[ -n "$DB_BACKUP" && -f "$DB_BACKUP" && -n "${DB_NAME:-}" ]]; then
                gunzip -c "$DB_BACKUP" | mariadb "$DB_NAME" || log "ADATBÁZIS visszaállítási hiba"
            fi
            # A www-data (Apache) hozzáférését mindenképp állítsuk vissza, akkor is,
            # ha a tar nem őrizte meg az ACL-eket.
            chown -R root:dokypanel "$PANEL_DIR" "$AGENT_DIR" 2>/dev/null || true
            chmod 0750 /opt/dokypanel "$PANEL_DIR" 2>/dev/null || true
            chown -R dokypanel:dokypanel "$PANEL_DIR/storage" "$PANEL_DIR/bootstrap/cache" 2>/dev/null || true
            chmod -R u+rwX,g+rwX "$PANEL_DIR/storage" "$PANEL_DIR/bootstrap/cache" 2>/dev/null || true
            if command -v setfacl >/dev/null 2>&1; then
                setfacl -m u:www-data:--x /opt/dokypanel "$PANEL_DIR" 2>/dev/null || true
                setfacl -R -m u:www-data:rX "$PANEL_DIR/public" 2>/dev/null || true
            fi
            if [[ -n "${FPM_BACKUP_DIR:-}" && -d "$FPM_BACKUP_DIR" ]]; then
                for pool in dokypanel.conf dokypanel-pma.conf; do
                    if [[ -f "$FPM_BACKUP_DIR/$pool" ]]; then
                        cp -a "$FPM_BACKUP_DIR/$pool" "$FPM_POOL_DIR/$pool"
                    else
                        rm -f "$FPM_POOL_DIR/$pool"
                    fi
                done
            fi
            for unit in apache2 php8.4-fpm php8.5-fpm dokypanel-agent; do
                systemctl try-reload-or-restart "$unit" >/dev/null 2>&1 || true
            done
            ROLLED=true
            log "A korábbi állapot visszaállítva."
        else
            log "A visszaállítás sikertelen."
        fi
    fi
}

fail() {
    local reason="$1"
    trap - ERR
    log "HIBA: $reason"
    rollback "$reason"
    write_state false false "$reason" "$ROLLED" "$(date -Iseconds)" || true
    exit 1
}

cleanup() {
    rm -rf "${TMP_DIR:-}"
    if [[ -n "${TMP_CONF:-}" ]]; then
        rm -f "$TMP_CONF"
    fi
    panel_maintenance up
}
trap 'fail "váratlan hiba a(z) ${LINENO}. sorban"' ERR
trap cleanup EXIT

OLD_VERSION="$(read_version "$PANEL_DIR/config/dokypanel.php")"
[[ -n "$OLD_VERSION" ]] || fail "a jelenlegi panelverzió nem olvasható"
log "== DokyPanel önfrissítés: $OLD_VERSION -> $TARGET (id: $ID)"

# Ugyanaz a zár védi az automatikus karbantartást és a többi frissítési feladatot.
LOCK_PATH="/run/dokypanel/maintenance.lock"
exec 9>"$LOCK_PATH"
if ! flock -n 9; then
    reason="már fut egy karbantartási vagy frissítési feladat"
    log "HIBA: $reason"
    write_state false false "$reason" false "$(date -Iseconds)" || true
    exit 1
fi
write_state true false "" false ""

DB_NAME="$(env_value /etc/dokypanel/panel.env PANEL_DB_NAME)"
[[ -n "$DB_NAME" ]] || DB_NAME="dokypanel"
PANEL_HOST="$(env_value "$PANEL_ENV" DOKYPANEL_PANEL_HOST)"
SERVER_HOSTNAME="$(env_value "$PANEL_ENV" DOKYPANEL_SERVER_HOSTNAME)"
[[ -n "$SERVER_HOSTNAME" ]] || SERVER_HOSTNAME="$(hostname -f 2>/dev/null || hostname)"

TMP_DIR="$(mktemp -d /tmp/dokypanel-update.XXXXXX)"
log "Kiadás letöltése: $ARCHIVE_URL"
curl -fsSL --max-time 300 -o "$TMP_DIR/release.tar.gz" "$ARCHIVE_URL" || fail "a kiadás letöltése sikertelen"
curl -fsSL --max-time 60 -o "$TMP_DIR/release.sha256" "${RELEASE_BASE}/${SHA_NAME}" || fail "a kiadás ellenőrzőösszege nem érhető el"
curl -fsSL --max-time 60 -o "$TMP_DIR/release.sig" "${RELEASE_BASE}/${SIG_NAME}" || fail "a kiadás aláírása nem érhető el"
command -v ssh-keygen >/dev/null 2>&1 || fail "az ssh-keygen nem érhető el a kiadás aláírásának ellenőrzéséhez"
printf 'dokypanel-release %s\n' "$RELEASE_PUBKEY" >"$TMP_DIR/allowed_signers"
ssh-keygen -Y verify -f "$TMP_DIR/allowed_signers" -I dokypanel-release -n dokypanel-release \
    -s "$TMP_DIR/release.sig" <"$TMP_DIR/release.sha256" >/dev/null 2>&1 \
    || fail "a kiadás aláírása érvénytelen – a frissítés megszakítva"
EXPECTED_SHA="$(awk 'NF {print tolower($1); exit}' "$TMP_DIR/release.sha256")"
[[ "$EXPECTED_SHA" =~ ^[0-9a-f]{64}$ ]] || fail "a kiadás ellenőrzőösszege érvénytelen"
ACTUAL_SHA="$(sha256sum "$TMP_DIR/release.tar.gz" | awk '{print tolower($1)}')"
[[ "$ACTUAL_SHA" == "$EXPECTED_SHA" ]] || fail "a kiadás SHA256 ellenőrzése sikertelen – a frissítés megszakítva"
tar -xzf "$TMP_DIR/release.tar.gz" -C "$TMP_DIR" || fail "a kiadás kicsomagolása sikertelen"
SRC_DIR="$(find "$TMP_DIR" -mindepth 1 -maxdepth 1 -type d | head -n 1)"
[[ -n "$SRC_DIR" && -f "$SRC_DIR/installer/dokypanel-install.sh" ]] || fail "hibás kiadási csomag"
NEW_VERSION="$(read_version "$SRC_DIR/panel/config/dokypanel.php")"
[[ "$NEW_VERSION" == "$TARGET" ]] || fail "a csomag verziója ($NEW_VERSION) nem egyezik a kért verzióval ($TARGET)"

STAMP="$(date +%Y%m%d-%H%M%S)"
BACKUP_TAR="$BACKUP_DIR/panel-old-${OLD_VERSION}-${STAMP}.tar.gz"
DB_BACKUP="$BACKUP_DIR/panel-db-old-${OLD_VERSION}-${STAMP}.sql.gz"
log "Mentés: $BACKUP_TAR és $DB_BACKUP"
tar --acls --xattrs -czf "$BACKUP_TAR" -C /opt/dokypanel panel agent || fail "a panel mentése sikertelen"
mariadb-dump --single-transaction --quick "$DB_NAME" | gzip -c >"$DB_BACKUP" || fail "az adatbázis mentése sikertelen"
chmod 0600 "$BACKUP_TAR" "$DB_BACKUP"
ROLLBACK_READY=1
ls -1t "$BACKUP_DIR"/panel-old-*.tar.gz 2>/dev/null | tail -n +3 | xargs -r rm -f
ls -1t "$BACKUP_DIR"/panel-db-old-*.sql.gz 2>/dev/null | tail -n +3 | xargs -r rm -f

FPM_BACKUP_DIR="$BACKUP_DIR/panel-fpm-old-${OLD_VERSION}-${STAMP}"
mkdir -p "$FPM_BACKUP_DIR"
for pool in dokypanel.conf dokypanel-pma.conf; do
    if [[ -f "$FPM_POOL_DIR/$pool" ]]; then
        cp -a "$FPM_POOL_DIR/$pool" "$FPM_BACKUP_DIR/$pool"
    fi
done

CONF_ARGS=()
if [[ -f "$CONF" ]]; then
    CONF_ARGS=(--config "$CONF")
else
    TMP_CONF="$(mktemp /tmp/dokypanel-update-conf.XXXXXX)"
    cat >"$TMP_CONF" <<EOF
PANEL_HOST=${PANEL_HOST}
SERVER_HOSTNAME=${SERVER_HOSTNAME}
ADMIN_EMAIL=admin@${SERVER_HOSTNAME}
TIMEZONE=Europe/Budapest
EOF
    CONF_ARGS=(--config "$TMP_CONF")
fi

log "Karbantartási mód bekapcsolása az önfrissítés idejére"
panel_maintenance down
log "Telepítés: panel ($TARGET)"
bash "$SRC_DIR/installer/dokypanel-install.sh" "${CONF_ARGS[@]}" --non-interactive --stage panel || fail "a panel telepítése sikertelen"
log "Telepítés: web ($TARGET)"
DOKYPANEL_SKIP_MIGRATIONS=1 bash "$SRC_DIR/installer/dokypanel-install.sh" "${CONF_ARGS[@]}" --non-interactive --stage web || fail "a web konfiguráció frissítése sikertelen"
# A migrációk külön, pontosan egyszer futnak le; ide kerül minden meglévő
# telepítésre vonatkozó rendszerbeállítás-javítás.
log "Migrációk futtatása ($TARGET)"
bash "$SRC_DIR/installer/dokypanel-install.sh" "${CONF_ARGS[@]}" --non-interactive --stage migrate || fail "a migrációk futtatása sikertelen"
log "Telepítés: agent ($TARGET)"
bash "$SRC_DIR/installer/dokypanel-install.sh" "${CONF_ARGS[@]}" --non-interactive --stage agent || fail "az agent frissítése sikertelen"
panel_maintenance up

log "Utóellenőrzés"
INSTALLED_NOW="$(read_version "$PANEL_DIR/config/dokypanel.php")"
[[ "$INSTALLED_NOW" == "$TARGET" ]] || fail "a telepített verzió ($INSTALLED_NOW) nem egyezik a kérttel ($TARGET)"
for unit in dokypanel-agent apache2 php8.4-fpm; do
    systemctl is-active --quiet "$unit" || fail "a(z) $unit szolgáltatás nem aktív"
done
if [[ -n "$PANEL_HOST" ]]; then
    HTTP_CODE="$(curl -sk -o /dev/null -w '%{http_code}' --max-time 15 --resolve "${PANEL_HOST}:443:127.0.0.1" "https://${PANEL_HOST}/up" || true)"
    [[ "$HTTP_CODE" == "200" ]] || fail "a panel nem válaszol megfelelően (HTTP ${HTTP_CODE:-0})"
fi

trap - ERR
rm -rf "$FPM_BACKUP_DIR"
log "== Kész: $OLD_VERSION -> $TARGET"
write_state false true "" false "$(date -Iseconds)"
