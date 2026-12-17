#!/bin/bash
# REMOVE hook: uninstall persistent install (with small config backup) and WebGUI files.
PLUGIN_DIR="/boot/config/plugins/hermes-agent"
if [ -f "$PLUGIN_DIR/uninstall-hermes.sh" ]; then
  bash "$PLUGIN_DIR/uninstall-hermes.sh"
fi
removepkg "/boot/config/plugins/hermes-agent/hermes-agent-@@VERSION@@-x86_64-1.txz" 2>/dev/null || true
rm -rf "/usr/local/emhttp/plugins/hermes-agent"
rm -f /boot/config/plugins/hermes-agent/hermes-agent-*.txz \
      /boot/config/plugins/hermes-agent/hermes-agent-*.md5
echo "hermes-agent: removed."
