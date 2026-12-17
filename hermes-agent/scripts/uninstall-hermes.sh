#!/bin/bash
# uninstall-hermes.sh — remove Hermes Agent and persistent data from /boot.
# Saves a small config/skills backup first (no state.db / tools / caches).
set -u

PLUGIN_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" 2>/dev/null && pwd || echo /boot/config/plugins/hermes-agent)"
PERSIST="${HA_PERSIST:-$PLUGIN_DIR/persist}"
HOME_REAL="$PERSIST/hermes-home"
BACKUP_DIR="${HA_BACKUP_DIR:-/boot/config}"
GO_FILE="${HA_GO_FILE:-/boot/config/go}"

log() { echo "[hermes-agent] $*"; logger -t "hermes-agent" "$*" 2>/dev/null || true; }

if [ -L "$PERSIST" ] && [ -f "$PLUGIN_DIR/hermes-storage.sh" ]; then
  # shellcheck disable=SC1091
  . "$PLUGIN_DIR/hermes-storage.sh"
fi
if [ -L "$PERSIST" ] && declare -F hermes_ensure_storage >/dev/null 2>&1; then
  hermes_ensure_storage || { log "ERROR: external persist storage unavailable; refusing to uninstall."; exit 1; }
fi

backup_config() {
  [ -d "$HOME_REAL" ] || return 0
  local stamp backup f d
  local items=()
  stamp="$(date +%Y%m%d-%H%M%S)"
  backup="$BACKUP_DIR/hermes-agent-backup-$stamp.tar.gz"
  mkdir -p "$BACKUP_DIR" 2>/dev/null || return 0
  for f in config.yaml .env auth.json SOUL.md; do
    [ -e "$HOME_REAL/$f" ] && items+=("$f")
  done
  for d in skills memories cron plugins profiles; do
    [ -d "$HOME_REAL/$d" ] && items+=("$d")
  done
  if [ ${#items[@]} -eq 0 ]; then
    log "No config files to back up."
    return 0
  fi
  if tar -czf "$backup" -C "$HOME_REAL" \
      --exclude='state.db*' --exclude='*/state.db*' \
      --exclude='cache' --exclude='*/cache' \
      --exclude='node_modules' --exclude='*/node_modules' \
      "${items[@]}" 2>/dev/null; then
    chmod 0600 "$backup" 2>/dev/null || true
    log "Saved small config backup: $backup"
  else
    rm -f "$backup" 2>/dev/null || true
    log "WARNING: config backup failed; continuing with removal."
  fi
}

# Stop gateway processes started from this persisted install before deleting files.
stop_gateway() {
  local pf="$HOME_REAL/gateway.pid" pid d launcher=""
  [ -f "$pf" ] || return 0
  pid="$(sed -n 's/.*"pid"[[:space:]]*:[[:space:]]*\([0-9][0-9]*\).*/\1/p' "$pf" 2>/dev/null | head -n1)"
  case "$pid" in ''|*[!0-9]*) return 0 ;; esac
  kill -0 "$pid" 2>/dev/null || return 0
  for d in "$PERSIST/lib/hermes-agent" "$HOME_REAL/hermes-agent"; do
    if [ -f "$d/.hermes/bin/hermes" ]; then launcher="$d/.hermes/bin/hermes"; break; fi
  done
  if [ -n "$launcher" ]; then
    log "Stopping running Hermes gateway (pid $pid)..."
    HERMES_HOME="$HOME_REAL" timeout 25 "$launcher" gateway stop --all --yes >/dev/null 2>&1 || true
  fi
  if kill -0 "$pid" 2>/dev/null; then
    log "WARNING: gateway pid $pid still running after stop request; leaving process untouched."
  fi
}

log "Removing Hermes Agent..."
backup_config
stop_gateway
bash "$PLUGIN_DIR/rc.hermes-agent" stop || true
if [ -L "$PERSIST" ]; then
  persist_target="$(readlink -f "$PERSIST" 2>/dev/null || true)"
  case "$persist_target" in
    /mnt/?*/?*) ;;
    *) log "ERROR: refusing to delete unexpected persist symlink target: $persist_target"; exit 1 ;;
  esac
  if mountpoint -q "$persist_target" 2>/dev/null; then
    log "ERROR: persist target is a mountpoint: $persist_target"; exit 1
  fi
  if [ -d "$persist_target" ]; then
    rm -rf -- "$persist_target" || log "WARNING: could not fully remove $persist_target"
  fi
  rm -f "$PERSIST"
  rmdir "$(dirname "$persist_target")" 2>/dev/null || true
else
  rm -rf "$PERSIST"
fi
if [ -f "$GO_FILE" ]; then
  sed -i "\#${PLUGIN_DIR}/rc.hermes-agent start#d; /Hermes Agent - restore symlinks on boot/d" "$GO_FILE" 2>/dev/null \
    || log "WARNING: could not clean boot hook from $GO_FILE"
fi
rm -f "$PLUGIN_DIR/debug.log" "$PLUGIN_DIR/debug.log.old" "$PLUGIN_DIR/last_action.log" \
      "$PLUGIN_DIR/action.status" "$PLUGIN_DIR/action.lock" "$PLUGIN_DIR/action.runner" \
      "$PLUGIN_DIR/action.pid" "$PLUGIN_DIR/storage.conf" 2>/dev/null || true
rm -rf "$PLUGIN_DIR/config-backups" 2>/dev/null || true
log "Hermes Agent removed."
