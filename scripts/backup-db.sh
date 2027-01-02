#!/bin/bash
# Dumps the production database, checks the dump and sends an encrypted copy offsite.
# Runs on the host from cron. Usage: backup-db.sh [database container]
#
# Offsite settings live in ~/.config/entropiq/backup.env (mode 600), see docs/deployment-guide.md 4.5.
# Without that file only the local dump is made. The server holds the public key and cannot decrypt the copies.

set -euo pipefail

umask 077

PROJECT_DIR="$(cd "$(dirname "$0")/.." && pwd)"
BACKUP_DIR="/var/backups/entropiq"
CONTAINER_NAME="${1:-entropiq-prod-pgsql}"
RETENTION_DAYS=7
TIMESTAMP="$(date +%Y%m%d_%H%M%S)"
BACKUP_NAME="entropiq_${TIMESTAMP}"
BACKUP_FILE="${BACKUP_DIR}/${BACKUP_NAME}.dump"
TMP_FILE="${BACKUP_FILE}.tmp"
OFFSITE_CONFIG="${OFFSITE_CONFIG:-${HOME}/.config/entropiq/backup.env}"

env_value() {
    local key="$1"
    local default="${2:-}"

    if [ -n "${!key:-}" ]; then
        echo "${!key}"
        return
    fi

    if [ -f "${PROJECT_DIR}/.env" ]; then
        local value
        value="$(grep -E "^${key}=" "${PROJECT_DIR}/.env" | tail -n 1 | cut -d '=' -f2- | tr -d "\"'")"
        if [ -n "${value}" ]; then
            echo "${value}"
            return
        fi
    fi

    echo "${default}"
}

# Reads the whole dump, so a truncated file fails here, unlike with `pg_restore -l`.
# Prints the row count of every table and the accounts deleted so far (id and time only).
describe_dump() {
    docker exec -i "${CONTAINER_NAME}" pg_restore -f - < "$1" | awk '
        !table && /^COPY public\./ && / FROM stdin;$/ {
            table = $2; sub(/^public\./, "", table); gsub(/"/, "", table); rows = 0; id = deleted = 0
            if (table == "users") {
                columns = $0; sub(/^[^(]*\(/, "", columns); sub(/\).*$/, "", columns)
                n = split(columns, name, /, /)
                for (i = 1; i <= n; i++) { if (name[i] == "id") id = i; if (name[i] == "deleted_at") deleted = i }
            }
            next
        }
        table && $0 == "\\." { print "rows " table " " rows; table = ""; tables++; next }
        table {
            rows++
            if (deleted) { split($0, value, "\t"); if (value[deleted] != "\\N") print "deleted " value[id] " " value[deleted] }
        }
        END { if (!tables) exit 1 }
    '
}

offsite_copy() {
    local key file sum encrypted_sum
    for key in S3_ENDPOINT S3_REGION S3_BUCKET S3_ACCESS_KEY_ID S3_SECRET_ACCESS_KEY AGE_RECIPIENT; do
        if [ -z "${!key:-}" ]; then
            echo "[$(date)] ERROR: ${key} is not set in ${OFFSITE_CONFIG}" >&2
            return 1
        fi
    done

    # Passed through the environment: command arguments are visible in the process list.
    export RCLONE_CONFIG=/dev/null
    export RCLONE_CONFIG_OFFSITE_TYPE=s3 RCLONE_CONFIG_OFFSITE_PROVIDER=Other
    export RCLONE_CONFIG_OFFSITE_ENDPOINT="${S3_ENDPOINT}" RCLONE_CONFIG_OFFSITE_REGION="${S3_REGION}"
    export RCLONE_CONFIG_OFFSITE_ACCESS_KEY_ID="${S3_ACCESS_KEY_ID}"
    export RCLONE_CONFIG_OFFSITE_SECRET_ACCESS_KEY="${S3_SECRET_ACCESS_KEY}"
    export RCLONE_CONFIG_OFFSITE_NO_CHECK_BUCKET=true

    age -r "${AGE_RECIPIENT}" -o "${WORK_DIR}/${BACKUP_NAME}.dump.age" "${BACKUP_FILE}" || return 1
    sum="$(sha256sum < "${BACKUP_FILE}" | cut -d ' ' -f1)" || return 1
    encrypted_sum="$(sha256sum < "${WORK_DIR}/${BACKUP_NAME}.dump.age" | cut -d ' ' -f1)" || return 1
    {
        echo "name ${BACKUP_NAME}"
        echo "created $(date +%s)"
        echo "sha256 ${sum}"
        echo "sha256_encrypted ${encrypted_sum}"
        cat "${WORK_DIR}/contents"
    } > "${WORK_DIR}/manifest" || return 1
    age -r "${AGE_RECIPIENT}" -o "${WORK_DIR}/${BACKUP_NAME}.manifest.age" "${WORK_DIR}/manifest" || return 1

    # The manifest goes last: a copy without one is incomplete.
    for file in "${BACKUP_NAME}.dump.age" "${BACKUP_NAME}.manifest.age"; do
        rclone copyto "${WORK_DIR}/${file}" "offsite:${S3_BUCKET}/db/${file}" \
            --retries 3 --retries-sleep 10s --low-level-retries 3 --contimeout 15s --timeout 60s || return 1
    done
}

DB_NAME="$(env_value DB_DATABASE entropiq)"
DB_USER="$(env_value DB_USERNAME entropiq)"

mkdir -p "${BACKUP_DIR}"
chmod 700 "${BACKUP_DIR}"

WORK_DIR="$(mktemp -d)"
trap 'rm -rf "${TMP_FILE}" "${WORK_DIR}"' EXIT
trap 'exit 1' INT TERM

docker exec "${CONTAINER_NAME}" pg_dump -U "${DB_USER}" -Fc --exclude-table-data='pulse_*' "${DB_NAME}" > "${TMP_FILE}"
chmod 600 "${TMP_FILE}"

if [ ! -s "${TMP_FILE}" ]; then
    echo "[$(date)] ERROR: Backup failed or empty" >&2
    exit 1
fi

if ! describe_dump "${TMP_FILE}" > "${WORK_DIR}/contents"; then
    echo "[$(date)] ERROR: Backup cannot be read to the end" >&2
    exit 1
fi

mv "${TMP_FILE}" "${BACKUP_FILE}"
chmod 600 "${BACKUP_FILE}"

echo "[$(date)] Backup created: ${BACKUP_FILE} ($(du -h "${BACKUP_FILE}" | cut -f1))"

find "${BACKUP_DIR}" -name "entropiq_*.dump" -mtime +${RETENTION_DAYS} -delete
find "${BACKUP_DIR}" -name "entropiq_*.sql.gz" -mtime +${RETENTION_DAYS} -delete

echo "[$(date)] Old backups cleaned (retention: ${RETENTION_DAYS} days)"

if [ ! -f "${OFFSITE_CONFIG}" ]; then
    echo "[$(date)] Offsite copy skipped: ${OFFSITE_CONFIG} not found"
    exit 0
fi

# shellcheck source=/dev/null
. "${OFFSITE_CONFIG}"

if ! offsite_copy; then
    echo "[$(date)] ERROR: Offsite copy failed, the local dump is kept" >&2
    exit 1
fi

echo "[$(date)] Offsite copy sent: ${BACKUP_NAME}"
