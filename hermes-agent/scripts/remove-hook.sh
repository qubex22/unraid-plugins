#!/bin/bash
# REMOVE: drop the shim (links, boot-hook remnants, legacy files). Hermes itself and its
# data in persist are deliberately left untouched; delete the persist directory yourself
# to remove the installation.
set -u
PLUGIN_DIR="/boot/config/plugins/hermes-agent"

bash "$PLUGIN_DIR/rc.hermes-agent" stop 2>/dev/null || true
if [ -f /boot/config/go ]; then
  sed -i '\#/boot/config/plugins/hermes-agent/rc.hermes-agent start#d; /^# Hermes Agent - restore symlinks on boot$/d' /boot/config/go 2>/dev/null || true
fi
rm -rf /usr/local/emhttp/plugins/hermes-agent 2>/dev/null || true
rm -f /etc/profile.d/hermes-agent.sh 2>/dev/null || true
[ -L /usr/local/lib/hermes-agent ] && rm -f /usr/local/lib/hermes-agent
[ -L /usr/local/share/uv ] && rm -f /usr/local/share/uv
[ -L /usr/local/bin/hermes-agent ] && rm -f /usr/local/bin/hermes-agent
echo "hermes-agent: plugin removed. Hermes and its data remain in $PLUGIN_DIR/persist (delete that directory to remove Hermes too)."
