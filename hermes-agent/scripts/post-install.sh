#!/bin/bash
# POST-INSTALL: runs when the plugin is installed and at every boot (rc.local runs
# `plugin install` on each /boot/config/plugins/*.plg). This plugin is only a persistence
# shim: it never installs, updates, configures or starts Hermes.
set -u
PLUGIN_DIR="/boot/config/plugins/hermes-agent"
HA_VERSION="@@VERSION@@"

# The plugin manager does not replace existing same-path FILE entries on upgrade, so this
# version's scripts arrive under versioned names; refresh the stable copies used everywhere.
for pair in "rc.hermes-agent-$HA_VERSION:rc.hermes-agent" "hermes-storage-$HA_VERSION.sh:hermes-storage.sh"; do
  src="$PLUGIN_DIR/${pair%%:*}"; dst="$PLUGIN_DIR/${pair##*:}"
  if [ -f "$src" ] && ! cmp -s "$src" "$dst" 2>/dev/null; then cp -f "$src" "$dst" && chmod 0755 "$dst"; fi
done
for f in "$PLUGIN_DIR"/rc.hermes-agent-* "$PLUGIN_DIR"/hermes-storage-*.sh; do
  case "$f" in
    *-"$HA_VERSION"|*"-$HA_VERSION.sh") ;;
    *) [ -f "$f" ] && rm -f "$f" ;;
  esac
done

# Payload of earlier plugin versions (WebGUI page, installer/updater/uninstaller scripts,
# package + checksum, misc files): not used anymore, remove so the plugin dir stays minimal.
rm -f "$PLUGIN_DIR"/install-hermes.sh "$PLUGIN_DIR"/update-hermes.sh "$PLUGIN_DIR"/uninstall-hermes.sh \
      "$PLUGIN_DIR"/hermes-agent-*.txz "$PLUGIN_DIR"/hermes-agent-*.md5 \
      "$PLUGIN_DIR"/test_mask.php "$PLUGIN_DIR"/verify_remote.sh \
      "$PLUGIN_DIR"/hermes-agent.plg "$PLUGIN_DIR"/hermes-agent-*.bak \
      "$PLUGIN_DIR"/action.status "$PLUGIN_DIR"/last_action.log "$PLUGIN_DIR"/debug.log 2>/dev/null || true
rm -rf /usr/local/emhttp/plugins/hermes-agent 2>/dev/null || true

# Boot restore hook. rc.local calls `plugin install` on each /boot/config/plugins/*.plg at
# boot, but for an already-installed plg that is a no-op ("not re-installing same plugin"),
# so POST-INSTALL does NOT run at boot. One line in /boot/config/go (run after emhttpd
# starts) invokes the link restore; added idempotently here and removed by REMOVE.
if [ -f /boot/config/go ] && ! grep -q 'hermes-agent/rc.hermes-agent start' /boot/config/go; then
  printf '\n# Hermes Agent - restore symlinks on boot\nbash /boot/config/plugins/hermes-agent/rc.hermes-agent start\n' >> /boot/config/go 2>/dev/null || true
fi

# Ramdisk leftovers this plugin no longer creates (only symlinks / its own wrapper/snippet).
[ -L /usr/local/lib/hermes-agent ] && rm -f /usr/local/lib/hermes-agent
[ -L /usr/local/share/uv ] && rm -f /usr/local/share/uv
if [ -L /usr/local/bin/hermes-agent ]; then
  rm -f /usr/local/bin/hermes-agent
elif [ -f /usr/local/bin/hermes-agent ] && grep -q 'hermes-agent-plugin wrapper' /usr/local/bin/hermes-agent 2>/dev/null; then
  rm -f /usr/local/bin/hermes-agent
fi
for n in hermes hermes-acp hermes-agent; do
  [ -L "/root/.local/bin/$n" ] && rm -f "/root/.local/bin/$n"
done
rm -f /etc/profile.d/hermes-agent.sh 2>/dev/null || true

# Register with the Plugins tab, then restore links (deferred at boot until persist mounts).
ln -sfn /boot/config/plugins/hermes-agent.plg /var/log/plugins/hermes-agent.plg 2>/dev/null || true
bash "$PLUGIN_DIR/rc.hermes-agent" start --background-if-needed || true
exit 0
