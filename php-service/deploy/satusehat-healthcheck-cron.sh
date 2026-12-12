#!/usr/bin/env bash
set -euo pipefail

SERVICE="satusehat-orchestrator.service"
STATE_DB="/root/addon-simrs-khanza/php-service/logs/satusehat_state.sqlite"

if ! systemctl is-active --quiet "$SERVICE"; then
    echo "[ALERT] $SERVICE is NOT active at $(date '+%Y-%m-%d %H:%M:%S')" >&2
    systemctl restart "$SERVICE"
    exit 1
fi

if [[ -f "${STATE_DB}-wal" ]]; then
    WAL_SIZE=$(stat -c%s "${STATE_DB}-wal" 2>/dev/null || echo 0)
    echo "[OK] $SERVICE active | WAL=${WAL_SIZE} bytes"
else
    echo "[OK] $SERVICE active"
fi
