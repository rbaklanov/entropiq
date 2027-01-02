#!/usr/bin/env bash
# Proves that a backup restores: loads it into a throwaway container without network and compares row counts.
#
#   verify-backup.sh local <dump> [live container]   on the server, compares with the live database (read only)
#   verify-backup.sh offsite [name]                  on your computer, never on the server: downloads the latest
#                                                    (or the named) offsite copy and compares it with its manifest
#
# The offsite mode reads ~/.config/entropiq/backup-check.env, see docs/deployment-guide.md 4.5, and asks for the
# private key, so the key is never stored on disk. Everything it downloads is removed at the end.
set -euo pipefail
umask 077

CHECK="entropiq-restore-check-$$"
CONFIG="${OFFSITE_CHECK_CONFIG:-${HOME}/.config/entropiq/backup-check.env}"
MAX_AGE_HOURS=12
WORK="$(mktemp -d)"
cleanup() {
    docker rm -f -v "$CHECK" > /dev/null 2>&1 || true
    rm -rf "$WORK"
}
trap cleanup EXIT
trap 'exit 1' INT TERM

fail() { echo "ERROR: $*" >&2; exit 1; }
usage() { sed -n '4,6p' "$0" >&2; exit 2; }
sha256() { if command -v sha256sum > /dev/null; then sha256sum < "$1"; else shasum -a 256 < "$1"; fi | cut -d ' ' -f1; }
manifest_value() { awk -v key="$1" '$1 == key { print $2; exit }' "$WORK/manifest"; }

ROWS_SQL="select table_name || ' ' || (xpath('/row/c/text()', query_to_xml(format('select count(*) as c from public.%I', table_name), false, true, '')))[1]::text from information_schema.tables where table_schema = 'public' and table_type = 'BASE TABLE' and table_name not like 'pulse\_%'"

restore() {
    docker run -d --name "$CHECK" --network none --memory 200m -e POSTGRES_PASSWORD=check postgres:16-alpine > /dev/null
    for i in $(seq 1 60); do
        docker exec "$CHECK" pg_isready -q -h 127.0.0.1 -U postgres && break
        [ "$i" -lt 60 ] || fail "check database did not start"
        sleep 1
    done
    docker exec "$CHECK" createdb -U postgres restored
    docker exec -i "$CHECK" pg_restore -U postgres -d restored --no-owner --no-acl --exit-on-error < "$1"
    echo "Restore: OK"
    docker exec -i "$CHECK" psql -X -At -v ON_ERROR_STOP=1 -U postgres -d restored <<< "$ROWS_SQL" | LC_ALL=C sort > "$WORK/restored"
}

compare() {
    [ -s "$WORK/expected" ] || fail "no tables found"
    cat "$WORK/restored"
    diff "$WORK/expected" "$WORK/restored" || fail "row counts differ (< expected, > restored)"
    echo "Row counts: OK, $(wc -l < "$WORK/expected" | tr -d ' ') tables"
}

check_local() {
    local live="${2:-entropiq-prod-pgsql}"
    restore "$1"
    docker exec -i "$live" sh -c 'psql -X -At -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "$POSTGRES_DB"' <<< "$ROWS_SQL" | LC_ALL=C sort > "$WORK/expected"
    compare
}

check_offsite() {
    local name="${1:-}" key created age_hours
    [ -f "$CONFIG" ] || fail "$CONFIG not found"
    # shellcheck source=/dev/null
    . "$CONFIG"
    export RCLONE_CONFIG=/dev/null RCLONE_CONFIG_OFFSITE_TYPE=s3 RCLONE_CONFIG_OFFSITE_PROVIDER=Other
    export RCLONE_CONFIG_OFFSITE_ENDPOINT="$S3_ENDPOINT" RCLONE_CONFIG_OFFSITE_REGION="$S3_REGION"
    export RCLONE_CONFIG_OFFSITE_ACCESS_KEY_ID="$S3_ACCESS_KEY_ID"
    export RCLONE_CONFIG_OFFSITE_SECRET_ACCESS_KEY="$S3_SECRET_ACCESS_KEY"

    if [ -z "$name" ]; then
        name="$(rclone lsf "offsite:$S3_BUCKET/db/" --include '*.manifest.age' | LC_ALL=C sort | tail -n 1)"
        name="${name%.manifest.age}"
        [ -n "$name" ] || fail "no offsite copies found"
    fi
    echo "Copy: $name"
    for file in "$name.manifest.age" "$name.dump.age"; do
        rclone copyto "offsite:$S3_BUCKET/db/$file" "$WORK/$file"
        [ -f "$WORK/$file" ] || fail "$file not found in the storage"
    done

    printf 'Private key (AGE-SECRET-KEY-..., input is hidden): ' >&2
    read -rs key
    echo >&2
    age -d -i <(printf '%s\n' "$key") -o "$WORK/manifest" "$WORK/$name.manifest.age" || fail "the manifest cannot be decrypted"
    age -d -i <(printf '%s\n' "$key") -o "$WORK/dump" "$WORK/$name.dump.age" || fail "the dump cannot be decrypted"
    key=""

    # Anyone with the public key can forge a manifest, and bash runs commands hidden in arithmetic operands.
    created="$(manifest_value created)"
    [[ "$created" =~ ^[1-9][0-9]{0,11}$ ]] || fail "the manifest has an invalid creation time"
    [ "$(manifest_value name)" = "$name" ] || fail "the manifest belongs to another copy"
    [ "$(manifest_value sha256_encrypted)" = "$(sha256 "$WORK/$name.dump.age")" ] || fail "checksum of the encrypted file differs"
    [ "$(manifest_value sha256)" = "$(sha256 "$WORK/dump")" ] || fail "checksum of the dump differs"
    echo "Checksums: OK"

    awk '$1 == "rows" { print $2, $3 }' "$WORK/manifest" | LC_ALL=C sort > "$WORK/expected"
    restore "$WORK/dump"
    compare
    echo "Deleted accounts recorded: $(grep -c '^deleted ' "$WORK/manifest" || true)"
    echo "Time: ${SECONDS}s"

    age_hours=$(( ($(date +%s) - created) / 3600 ))
    echo "Age of the copy: ${age_hours}h"
    [ -n "${1:-}" ] || [ "$age_hours" -lt "$MAX_AGE_HOURS" ] || fail "the latest copy is older than ${MAX_AGE_HOURS}h, check the backup log on the server"
}

case "${1:-}" in
    local) [ $# -ge 2 ] || usage; check_local "$2" "${3:-}" ;;
    offsite) check_offsite "${2:-}" ;;
    *) usage ;;
esac
