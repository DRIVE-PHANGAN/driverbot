#!/usr/bin/env bash
# Daily clean-up on the production server (run by root from /etc/cron.daily).
#
# Keeps the newest KEEP_BACKUPS completed database backups in BACKUP_DIR and,
# in RELEASES_DIR, the live release plus the KEEP_OTHER_RELEASES newest other
# releases (so a rollback target always stays). Only plain directories with the
# expected names are touched; symlinks, partial backups and anything else are
# left alone. DRY_RUN=1 only prints what would be removed.

set -Eeuo pipefail

BACKUP_DIR="${BACKUP_DIR:-/var/backups/drive-phangan}"
RELEASES_DIR="${RELEASES_DIR:-/srv/drive-phangan/releases}"
CURRENT_LINK="${CURRENT_LINK:-/srv/drive-phangan/current}"
KEEP_BACKUPS="${KEEP_BACKUPS:-14}"
KEEP_OTHER_RELEASES="${KEEP_OTHER_RELEASES:-2}"
DRY_RUN="${DRY_RUN:-0}"

log() {
    printf 'drive-phangan-retention: %s\n' "$*"
    if command -v logger >/dev/null 2>&1; then
        logger -t drive-phangan-retention -- "$*" || true
    fi
}

positive_integer() {
    [[ "$2" =~ ^[1-9][0-9]*$ ]] || { log "refusing: $1 must be a positive integer, got '$2'"; exit 1; }
}

remove_dir() {
    local path="$1"
    if [[ "$DRY_RUN" == "1" ]]; then
        log "would remove $path"
    else
        rm -rf -- "$path"
        log "removed $path"
    fi
}

positive_integer KEEP_BACKUPS "$KEEP_BACKUPS"
positive_integer KEEP_OTHER_RELEASES "$KEEP_OTHER_RELEASES"

# Backups: backup-<UTC stamp>-<id>, complete only when manifest.json exists.
if [[ -d "$BACKUP_DIR" && ! -L "$BACKUP_DIR" ]]; then
    mapfile -t backups < <(
        find "$BACKUP_DIR" -mindepth 1 -maxdepth 1 -type d -name 'backup-*' ! -name '*.partial' \
            -exec test -f '{}/manifest.json' ';' -printf '%f\n' \
            | grep -E '^backup-[0-9]{8}T[0-9]{6}Z-[A-Za-z0-9]+$' | sort
    )
    if (( ${#backups[@]} > KEEP_BACKUPS )); then
        for name in "${backups[@]:0:${#backups[@]}-KEEP_BACKUPS}"; do
            remove_dir "${BACKUP_DIR}/${name}"
        done
    fi
    log "backups kept: $(( ${#backups[@]} < KEEP_BACKUPS ? ${#backups[@]} : KEEP_BACKUPS ))"
else
    log "no backup directory at $BACKUP_DIR"
fi

# Releases: <UTC stamp>-<12 hex>; the live one is never removed.
if [[ -d "$RELEASES_DIR" && ! -L "$RELEASES_DIR" && -L "$CURRENT_LINK" ]]; then
    live="$(basename -- "$(readlink -f -- "$CURRENT_LINK")")"
    if [[ ! -d "${RELEASES_DIR}/${live}" ]]; then
        log "refusing: the live release ${live} is not in ${RELEASES_DIR}"
        exit 1
    fi
    mapfile -t others < <(
        find "$RELEASES_DIR" -mindepth 1 -maxdepth 1 -type d -printf '%f\n' \
            | grep -E '^[0-9]{8}T[0-9]{6}Z-[0-9a-f]{12}$' | grep -vxF -- "$live" | sort
    )
    if (( ${#others[@]} > KEEP_OTHER_RELEASES )); then
        for name in "${others[@]:0:${#others[@]}-KEEP_OTHER_RELEASES}"; do
            remove_dir "${RELEASES_DIR}/${name}"
        done
    fi
    log "live release: ${live}"
else
    log "skipping releases: ${RELEASES_DIR} or ${CURRENT_LINK} missing"
fi
