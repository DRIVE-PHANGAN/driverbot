#!/usr/bin/env bash

set -Eeuo pipefail

SCRIPT_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
RETENTION="${SCRIPT_DIR}/../scripts/retention.sh"
TEST_ROOT="$(mktemp -d)"
trap 'rm -rf -- "$TEST_ROOT"' EXIT

export BACKUP_DIR="${TEST_ROOT}/backups" RELEASES_DIR="${TEST_ROOT}/releases" CURRENT_LINK="${TEST_ROOT}/current"
export KEEP_BACKUPS=3 KEEP_OTHER_RELEASES=2
mkdir -p "$BACKUP_DIR" "$RELEASES_DIR"

fail() { printf 'FAIL: %s\n' "$*" >&2; exit 1; }
exists() { [[ -e "$1" ]] || fail "expected $1 to stay"; }
gone() { [[ ! -e "$1" ]] || fail "expected $1 to be removed"; }

for day in 01 02 03 04 05 06; do
    mkdir "${BACKUP_DIR}/backup-202612${day}T191500Z-abc${day}"
    touch "${BACKUP_DIR}/backup-202612${day}T191500Z-abc${day}/manifest.json"
done
mkdir "${BACKUP_DIR}/backup-20261130T191500Z-nomanifest"           # incomplete: left alone
mkdir "${BACKUP_DIR}/backup-20261129T191500Z-old.partial"          # partial: left alone
mkdir "${BACKUP_DIR}/keep-me"                                      # foreign: left alone
ln -s "${BACKUP_DIR}/backup-20261201T191500Z-abc01" "${BACKUP_DIR}/backup-20261128T000000Z-link"

for stamp in 20261201T000000Z 20261202T000000Z 20261203T000000Z 20261204T000000Z 20261205T000000Z; do
    mkdir "${RELEASES_DIR}/${stamp}-0123456789ab"
done
mkdir "${RELEASES_DIR}/stage-handmade"
# The live release is an older one: it must stay, plus the two newest others.
ln -s "${RELEASES_DIR}/20261202T000000Z-0123456789ab" "$CURRENT_LINK"

DRY_RUN=1 bash "$RETENTION" >/dev/null
exists "${BACKUP_DIR}/backup-20261201T191500Z-abc01"
exists "${RELEASES_DIR}/20261201T000000Z-0123456789ab"

bash "$RETENTION" >/dev/null

gone "${BACKUP_DIR}/backup-20261201T191500Z-abc01"
gone "${BACKUP_DIR}/backup-20261202T191500Z-abc02"
gone "${BACKUP_DIR}/backup-20261203T191500Z-abc03"
exists "${BACKUP_DIR}/backup-20261204T191500Z-abc04"
exists "${BACKUP_DIR}/backup-20261205T191500Z-abc05"
exists "${BACKUP_DIR}/backup-20261206T191500Z-abc06"
exists "${BACKUP_DIR}/backup-20261130T191500Z-nomanifest"
exists "${BACKUP_DIR}/backup-20261129T191500Z-old.partial"
exists "${BACKUP_DIR}/keep-me"
[[ -L "${BACKUP_DIR}/backup-20261128T000000Z-link" ]] || fail "symlink must stay"

gone "${RELEASES_DIR}/20261201T000000Z-0123456789ab"
gone "${RELEASES_DIR}/20261203T000000Z-0123456789ab"
exists "${RELEASES_DIR}/20261202T000000Z-0123456789ab"
exists "${RELEASES_DIR}/20261204T000000Z-0123456789ab"
exists "${RELEASES_DIR}/20261205T000000Z-0123456789ab"
exists "${RELEASES_DIR}/stage-handmade"

# A second run changes nothing.
bash "$RETENTION" >/dev/null
exists "${BACKUP_DIR}/backup-20261204T191500Z-abc04"
exists "${RELEASES_DIR}/20261204T000000Z-0123456789ab"

# Bad settings stop before touching anything.
if KEEP_BACKUPS=0 bash "$RETENTION" >/dev/null 2>&1; then fail "KEEP_BACKUPS=0 must be refused"; fi

printf 'retention tests passed\n'
