#!/usr/bin/env bash
# H9028 — launcher for the n8n config canary on .91.
#
# Canonical logic lives in Systema-Sanscriticum scripts/n8n_config_canary.py and
# is deployed beside this file as /opt/n8n/n8n_config_canary.py (manifest row).
# This wrapper only pins the interpreter and the payload path so the systemd
# unit has one stable entry point:  bash /opt/n8n/n8n_config_canary.sh --selftest
#
# Exit codes are the canary's own: 0 ok · 2 alert · 3 operational error ·
# 1 selftest failure.
set -euo pipefail
DIR=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
PY=${N8N_CANARY_PY:-"$DIR/n8n_config_canary.py"}
[ -r "$PY" ] || { echo "n8n_config_canary: missing $PY" >&2; exit 78; }
exec python3 "$PY" "$@"
