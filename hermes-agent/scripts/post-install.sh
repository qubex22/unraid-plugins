#!/bin/bash
# POST-INSTALL: runs when the plugin is installed and at every boot (rc.local runs
# `plugin install` on each /boot/config/plugins/*.plg). This plugin is only a persistence
# shim: it never installs, updates, configures or starts Hermes.
set -u
PLUGIN_DIR="/boot/config/plugins/hermes-agent"

# Payload of earlier plugin versions (WebGUI page, installer/updater/uninstaller scripts,
# package + checksum, misc files): not used anymore, remove so the plugin dir stays minimal.
rm -f "$PLUGIN_DIR"/install-hermes.sh "$PLUGIN_DIR"/update-hermes.sh "$PLUGIN_DIR"/uninstall-hermes.sh \
      "$PLUGIN_DIR"/hermes-agent-*.txz "$PLUGIN_DIR"/hermes-agent-*.md5 \
      "$PLUGIN_DIR"/test_mask.php "$PLUGIN_DIR"/verify_remote.sh \
      "$PLUGIN_DIR"/hermes-agent.plg "$PLUGIN_DIR"/hermes-agent-*.bak \
      "$PLUGIN_DIR"/action.status "$PLUGIN_DIR"/last_action.log "$PLUGIN_DIR"/debug.log 2>/dev/null || true
rm -rf /usr/local/emhttp/plugins/hermes-agent 2>/dev/null || true

# 0.20.x added a /boot/config/go boot hook; the rc.local plugin-install pass now runs this
# script every boot, so drop that hook (idempotent; other lines untouched).
if [ -f /boot/config/go ]; then
  sed -i '\#/boot/config/plugins/hermes-agent/rc.hermes-agent start#d; /^# Hermes Agent - restore symlinks on boot$/d' /boot/config/go 2>/dev/null || true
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
