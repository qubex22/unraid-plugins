#!/bin/bash
# update-hermes.sh — update Hermes Agent in place (git checkout on /boot) and
# re-restore links. Restarts a gateway that was running before the update.
set -o pipefail

PLUGIN_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" 2>/dev/null && pwd || echo /boot/config/plugins/hermes-agent)"
PERSIST="${HA_PERSIST:-$PLUGIN_DIR/persist}"
HOME_REAL="$PERSIST/hermes-home"
ROOT_HOME="${HA_ROOT_HOME:-/root}"
BIN="${HA_BIN:-/usr/local/bin}"
export HERMES_HOME="$HOME_REAL"
export PATH="$BIN:/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin"

log() { echo "[hermes-agent] $*"; logger -t "hermes-agent" "$*" 2>/dev/null || true; }
die() { log "ERROR: $*"; exit 1; }

if [ -L "$PERSIST" ] && [ -f "$PLUGIN_DIR/hermes-storage.sh" ]; then
  # shellcheck disable=SC1091
  . "$PLUGIN_DIR/hermes-storage.sh"
fi
if [ -L "$PERSIST" ] && declare -F hermes_ensure_storage >/dev/null 2>&1; then
  hermes_ensure_storage || die "external persist storage is not mounted; check $PLUGIN_DIR/storage.conf"
  hermes_prepare_persist "$PERSIST" || die "persist link target is not ready"
fi

resolve_launcher() {
  local d
  for d in "$PERSIST/lib/hermes-agent" "$HOME_REAL/hermes-agent"; do
    if [ -f "$d/.hermes/bin/hermes" ]; then echo "$d/.hermes/bin/hermes"; return 0; fi
  done
  if [ -f "$PERSIST/bin/hermes" ]; then echo "$PERSIST/bin/hermes"; return 0; fi
  return 1
}

gateway_pid() {
  local pf="$HOME_REAL/gateway.pid" pid
  [ -f "$pf" ] || return 1
  pid="$(sed -n 's/.*"pid"[[:space:]]*:[[:space:]]*\([0-9][0-9]*\).*/\1/p' "$pf" 2>/dev/null | head -n1)"
  case "$pid" in ''|*[!0-9]*) return 1 ;; esac
  echo "$pid"
}

bash "$PLUGIN_DIR/rc.hermes-agent" start || die "rc.hermes-agent start failed"
HERMES_BIN="$(resolve_launcher || true)"
[ -n "$HERMES_BIN" ] || die "Hermes launcher not found; run install-hermes.sh first"

space_path="$PERSIST"
[ -e "$space_path" ] || space_path="$PLUGIN_DIR"
avail_kb="$(df -Pk "$space_path" 2>/dev/null | awk 'NR==2 {print $4}')"
if [ -n "$avail_kb" ]; then
  log "Free space on persist filesystem ($space_path) before update: $((avail_kb / 1024)) MiB"
  if [ "${HA_SKIP_SPACE_CHECK:-0}" != "1" ] && [ "$avail_kb" -lt $((1536 * 1024)) ]; then
    die "Not enough free space on the persist filesystem ($space_path: ${avail_kb} KiB available; need at least 1.5 GiB for an update). Free space and retry."
  fi
fi

old_pid="$(gateway_pid || true)"
was_running=0
if [ -n "$old_pid" ] && kill -0 "$old_pid" 2>/dev/null; then was_running=1; fi

log "Running: $HERMES_BIN update --yes"
"$HERMES_BIN" update --yes 2>&1
rc=$?
if [ "$rc" -ne 0 ]; then
  log "ERROR: hermes update failed (exit $rc)"
  exit "$rc"
fi

bash "$PLUGIN_DIR/rc.hermes-agent" start || die "rc.hermes-agent start failed after update"

if [ "$was_running" = "1" ]; then
  now_pid="$(gateway_pid || true)"
  if [ -z "$now_pid" ] || ! kill -0 "$now_pid" 2>/dev/null; then
    log "Gateway was running before the update and is not running now; starting it (gateway ensure)..."
    timeout 120 "$HERMES_BIN" gateway ensure 2>&1
    grc=$?
    [ "$grc" -eq 0 ] || log "WARNING: gateway ensure failed (exit $grc) - start it manually: $HERMES_BIN gateway ensure"
  fi
fi

version_line="$(timeout 30 "$HERMES_BIN" --version 2>/dev/null | head -n1 || true)"
[ -n "$version_line" ] && log "Now: $version_line"
log "Update complete."
