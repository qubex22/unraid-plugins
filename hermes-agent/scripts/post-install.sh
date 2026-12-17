#!/bin/bash
# POST-INSTALL: verify package, install WebGUI, restore links, register plugin,
# ensure /boot/config/go boot hook. Runs on plugin install and on every boot.
# It does NOT auto-run the multi-GB Hermes installer at boot; open
# Settings -> Utilities -> Hermes Agent and click Install instead.
set -u

PLUGIN_DIR="/boot/config/plugins/hermes-agent"
TXZ="$PLUGIN_DIR/hermes-agent-@@VERSION@@-x86_64-1.txz"
MD5="$PLUGIN_DIR/hermes-agent-@@VERSION@@-x86_64-1.md5"

if [ ! -f "$TXZ" ] || [ ! -f "$MD5" ]; then
  echo "ERROR: package or checksum missing ($TXZ / $MD5) - aborting"
  exit 1
fi
SUM1="$(md5sum "$TXZ" | awk '{print $1}')"
SUM2="$(awk '{print $1}' "$MD5")"
if [ -z "$SUM1" ] || [ "$SUM1" != "$SUM2" ]; then
  echo "ERROR: Package checksum mismatch - aborting"
  rm -f "$TXZ" "$MD5"
  exit 1
fi
if ! upgradepkg --install-new "$TXZ"; then
  echo "ERROR: upgradepkg failed"
  exit 1
fi

# Remove stale versioned packages from the plugin directory.
CUR_TXZ="$(basename "$TXZ")"
CUR_MD5="$(basename "$MD5")"
for f in "$PLUGIN_DIR"/hermes-agent-*.txz "$PLUGIN_DIR"/hermes-agent-*.md5; do
  [ -e "$f" ] || continue
  b="$(basename "$f")"
  [ "$b" = "$CUR_TXZ" ] || [ "$b" = "$CUR_MD5" ] || rm -f "$f"
done

chmod 755 /usr/local/emhttp/plugins/hermes-agent 2>/dev/null || true
chmod 644 /usr/local/emhttp/plugins/hermes-agent/* 2>/dev/null || true

bash "$PLUGIN_DIR/rc.hermes-agent" start --if-storage-ready || echo "hermes-agent: rc.hermes-agent start reported an error"

# Register with the Plugins tab (ShowPlugins.php checks symlinks in /var/log/plugins).
ln -sfn "/boot/config/plugins/hermes-agent.plg" "/var/log/plugins/hermes-agent.plg"

# Idempotent boot hook: append only when absent; never rewrite/reorder /boot/config/go.
GO="/boot/config/go"
if [ -f "$GO" ] && ! grep -Fq "$PLUGIN_DIR/rc.hermes-agent start" "$GO" 2>/dev/null; then
  {
    printf '\n# Hermes Agent - restore symlinks on boot\n'
    printf 'bash %s/rc.hermes-agent start\n' "$PLUGIN_DIR"
  } >> "$GO" || echo "hermes-agent: WARNING could not append boot hook to $GO"
fi

if [ ! -d "$PLUGIN_DIR/persist/lib/hermes-agent" ] && [ ! -d "$PLUGIN_DIR/persist/hermes-home/hermes-agent" ]; then
  echo "hermes-agent: Hermes Agent is not installed yet."
  echo " Open Settings -> Utilities -> Hermes Agent and click 'Install Hermes Agent'."
fi
echo ""
echo "-----------------------------------------------------------"
echo " hermes-agent plugin installed successfully."
echo " Go to Settings -> Utilities -> Hermes Agent."
echo "-----------------------------------------------------------"
