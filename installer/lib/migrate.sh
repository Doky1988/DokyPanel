#!/usr/bin/env bash
# Stage: migrate – idempotens migrációk meglévő telepítéseken.
# A panel önfrissítője a panel/web/agent frissítése után ezt a szakaszt futtatja,
# így minden rendszerbeállítás-javítás a hivatalos kiadással megérkezik.

stage_migrate() {
    log "Meglévő telepítés migrációinak futtatása"
    apply_existing_update_migrations
}
