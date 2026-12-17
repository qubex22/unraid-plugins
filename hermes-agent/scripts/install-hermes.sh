#!/bin/bash
# install-hermes.sh — persistent install of Hermes Agent on Unraid.
#
# Runs the official installer directly onto /boot (no ramdisk copy):
#   HERMES_HOME = <plugin>/persist/hermes-home        -> symlinked to /root/.hermes
#   INSTALL_DIR = <plugin>/persist/lib/hermes-agent   (via --dir)
#
# Works with the current upstream installer (v1.x), which installs its repo
# under $HERMES_HOME/hermes-agent by default and keeps runtime tools under
# $HERMES_HOME/tools; --dir keeps a single canonical location for this plugin.
set -o pipefail

PLUGIN_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" 2>/dev/null && pwd || echo /boot/config/plugins/hermes-agent)"
PERSIST="${HA_PERSIST:-$PLUGIN_DIR/persist}"
HERMES_HOME_REAL="$PERSIST/hermes-home"
INSTALL_DIR="$PERSIST/lib/hermes-agent"
ROOT_HOME="${HA_ROOT_HOME:-/root}"
ROOT_HERMES="$ROOT_HOME/.hermes"
GO_FILE="${HA_GO_FILE:-/boot/config/go}"
INSTALLER_URL="${HA_INSTALLER_URL:-https://hermes-agent.nousresearch.com/install.sh}"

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

already_installed() {
  [ -f "$INSTALL_DIR/.hermes/bin/hermes" ] && return 0
  [ -x "$INSTALL_DIR/venv/bin/python" ] && [ -f "$INSTALL_DIR/hermes" ] && return 0
  [ -f "$HERMES_HOME_REAL/hermes-agent/.hermes/bin/hermes" ] && return 0
  return 1
}

ensure_go_hook() {
  [ -f "$GO_FILE" ] || return 0
  if grep -Fq "$PLUGIN_DIR/rc.hermes-agent start" "$GO_FILE" 2>/dev/null; then
    return 0
  fi
  {
    printf '\n# Hermes Agent - restore symlinks on boot\n'
    printf 'bash %s/rc.hermes-agent start\n' "$PLUGIN_DIR"
  } >> "$GO_FILE" || log "WARNING: could not append boot hook to $GO_FILE"
}

link_root_home() {
  mkdir -p "$HERMES_HOME_REAL" "$ROOT_HOME" || die "could not create $HERMES_HOME_REAL"
  if [ -L "$ROOT_HERMES" ]; then
    ln -sfn "$HERMES_HOME_REAL" "$ROOT_HERMES" || die "could not update symlink $ROOT_HERMES"
  elif [ -e "$ROOT_HERMES" ]; then
    if [ -d "$ROOT_HERMES" ] && [ -z "$(ls -A "$ROOT_HERMES" 2>/dev/null)" ]; then
      rmdir "$ROOT_HERMES" || die "could not remove empty $ROOT_HERMES"
      ln -s "$HERMES_HOME_REAL" "$ROOT_HERMES" || die "could not create symlink $ROOT_HERMES"
    else
      die "$ROOT_HERMES exists and is not empty; move it aside (mv $ROOT_HERMES ${ROOT_HERMES}.bak) and retry"
    fi
  else
    ln -s "$HERMES_HOME_REAL" "$ROOT_HERMES" || die "could not create symlink $ROOT_HERMES"
  fi
}

if already_installed; then
  log "Hermes Agent is already installed in $PERSIST; restoring links."
  bash "$PLUGIN_DIR/rc.hermes-agent" start || die "rc.hermes-agent start failed"
  ensure_go_hook
  exit 0
fi

# Free-space preflight: fresh install is multi-GB (runtime tools + repo + deps).
space_path="$PERSIST"
[ -e "$space_path" ] || space_path="$PLUGIN_DIR"
avail_kb="$(df -Pk "$space_path" 2>/dev/null | awk 'NR==2 {print $4}')"
if [ -n "$avail_kb" ]; then
  log "Free space on persist filesystem ($space_path): $((avail_kb / 1024)) MiB"
  if [ "${HA_SKIP_SPACE_CHECK:-0}" != "1" ] && [ "$avail_kb" -lt $((8 * 1024 * 1024)) ]; then
    die "Not enough free space on the persist filesystem ($space_path: ${avail_kb} KiB available; need about 8 GiB). Free space and retry."
  fi
fi

link_root_home
mkdir -p "$PERSIST/lib" "$HERMES_HOME_REAL" || die "could not create persist directories"

# Download the official installer to a private temp file before running it.
tmp="$(mktemp /tmp/hermes-install.XXXXXX.sh)" || die "could not create temp file"
trap 'rm -f "$tmp"' EXIT
log "Downloading official Hermes installer..."
curl -fsSL --retry 3 --connect-timeout 15 "$INSTALLER_URL" -o "$tmp" || die "could not download installer from $INSTALLER_URL"
[ -s "$tmp" ] || die "downloaded installer is empty"
grep -q 'HERMES_HOME' "$tmp" || die "downloaded file does not look like the Hermes installer"

log "Running official Hermes installer (persist on /boot; browser/computer-use skipped)..."
bash "$tmp" --non-interactive --skip-browser --skip-computer-use --no-gateway-service \
  --hermes-home "$HERMES_HOME_REAL" --dir "$INSTALL_DIR" \
  || die "official installer failed; see log above"

# Verify what the installer produced.
if [ ! -f "$INSTALL_DIR/.hermes/bin/hermes" ] && [ ! -x "$INSTALL_DIR/venv/bin/python" ]; then
  die "installer finished but no launcher was found under $INSTALL_DIR"
fi
[ -d "$HERMES_HOME_REAL" ] || die "installer finished but HERMES_HOME is missing: $HERMES_HOME_REAL"

bash "$PLUGIN_DIR/rc.hermes-agent" start || die "rc.hermes-agent start failed"
ensure_go_hook
log "Install complete. Run: hermes"
