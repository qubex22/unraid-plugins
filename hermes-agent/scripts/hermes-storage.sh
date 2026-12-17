#!/bin/bash
# hermes-storage.sh — optional external persist storage helper for the plugin.
# Sourced by rc/install/update/uninstall (not executed on its own).
#
# Host config (not part of the plugin package):
#   /boot/config/plugins/hermes-agent/storage.conf
#     HA_STORAGE_UUID="<filesystem UUID>"
#     HA_STORAGE_MOUNTPOINT="/mnt/ssd"
#     HA_STORAGE_FSTYPE="btrfs"
#     HA_STORAGE_MOUNT_OPTIONS="noatime"
#     HA_STORAGE_WAIT_SECONDS="30"
#
# The mountpoint is normally an Unraid pool mounted during array start: wait
# for it first, then fall back to mounting the filesystem by UUID.

hermes_storage_conf() {
  echo "${HA_STORAGE_CONF:-/boot/config/plugins/hermes-agent/storage.conf}"
}

hermes_storage_ready() {
  local conf mp
  conf="$(hermes_storage_conf)"
  [ -f "$conf" ] || return 0
  # shellcheck disable=SC1090
  mp="$(. "$conf"; printf '%s' "${HA_STORAGE_MOUNTPOINT:-}")"
  [ -z "$mp" ] || mountpoint -q "$mp" 2>/dev/null
}

hermes_ensure_storage() {
  local conf mp uuid fstype opts wait i
  conf="$(hermes_storage_conf)"
  [ -f "$conf" ] || return 0
  # shellcheck disable=SC1090
  . "$conf"
  mp="${HA_STORAGE_MOUNTPOINT:-}"
  uuid="${HA_STORAGE_UUID:-}"
  fstype="${HA_STORAGE_FSTYPE:-auto}"
  opts="${HA_STORAGE_MOUNT_OPTIONS:-noatime}"
  wait="${HA_STORAGE_WAIT_SECONDS:-30}"
  case "$wait" in ''|*[!0-9]*) wait=30 ;; esac
  [ -n "$mp" ] || return 0
  case "$mp" in
    /mnt/?*) ;;
    *) echo "[hermes-agent] ERROR: HA_STORAGE_MOUNTPOINT must be under /mnt: $mp" >&2; return 1 ;;
  esac
  if mountpoint -q "$mp" 2>/dev/null; then return 0; fi
  if [ -z "$uuid" ]; then
    echo "[hermes-agent] ERROR: HA_STORAGE_UUID missing for $mp" >&2
    return 1
  fi
  for ((i = 0; i < wait; i++)); do
    mountpoint -q "$mp" 2>/dev/null && return 0
    sleep 1
  done
  if mountpoint -q "$mp" 2>/dev/null; then return 0; fi
  mkdir -p "$mp" 2>/dev/null || true
  if mount -t "$fstype" -o "$opts" "UUID=$uuid" "$mp" 2>/dev/null; then
    echo "[hermes-agent] Mounted external persist storage $mp (UUID=$uuid)" >&2
    return 0
  fi
  echo "[hermes-agent] ERROR: external persist storage not mounted at $mp (UUID=$uuid)" >&2
  return 1
}

# Refuse to operate on a persist symlink unless its storage is really mounted;
# create the target directory on that mounted filesystem if needed.
hermes_prepare_persist() {
  local persist="$1" target conf mp dir
  [ -L "$persist" ] || return 0
  target="$(readlink "$persist" 2>/dev/null || true)"
  case "$target" in
    /*) ;;
    *) echo "[hermes-agent] ERROR: persist symlink is not absolute: $persist -> $target" >&2; return 1 ;;
  esac
  conf="$(hermes_storage_conf)"
  mp=""
  if [ -f "$conf" ]; then
    # shellcheck disable=SC1090
    mp="$(. "$conf"; printf '%s' "${HA_STORAGE_MOUNTPOINT:-}")"
  fi
  if [ -n "$mp" ]; then
    if ! mountpoint -q "$mp" 2>/dev/null; then
      echo "[hermes-agent] ERROR: storage mountpoint $mp is not mounted; refusing to use $persist" >&2
      return 1
    fi
  else
    dir="$target"
    while [ ! -d "$dir" ] && [ "$dir" != "/" ]; do dir="$(dirname "$dir")"; done
    if [ "$(stat -c %d "$dir" 2>/dev/null || echo 0)" = "$(stat -c %d / 2>/dev/null || echo 1)" ]; then
      echo "[hermes-agent] ERROR: $target is on the root filesystem; external storage not mounted?" >&2
      return 1
    fi
  fi
  mkdir -p "$target" || { echo "[hermes-agent] ERROR: cannot create $target" >&2; return 1; }
  return 0
}
