# Hermes Agent plugin for Unraid

Persistent [Hermes Agent](https://hermes-agent.nousresearch.com) (Nous Research's
open-source AI agent) for Unraid.

The plugin runs the official Hermes installer with persistent paths directly on
`/boot` (the USB flash), so the checkout, runtime tools, config, sessions,
skills, profiles and gateway state survive reboots. It recognizes both the
plugin's canonical layout (`persist/lib/hermes-agent`) and upstream v1.x's
default layout (`persist/hermes-home/hermes-agent`).

## Requirements

- **Unraid 6.10.0** or newer
- Internet access (installer downloads from `hermes-agent.nousresearch.com`)
- **~8 GiB free on `/boot`** (or on an external persist filesystem, see below)
  for a fresh install; the persisted install is multi-GB (checkouts, managed
  Python/node tools, state). **Updates need at least 1.5 GiB free.** Check with
  `df -h /boot` before installing/updating.

## Install

1. In the Unraid WebGUI: **Plugins → Install Plugin** → paste:

   ```
   https://raw.githubusercontent.com/qubex22/unraid-plugins/refs/heads/main/hermes-agent/hermes-agent.plg
   ```

2. Open **Settings → Utilities → Hermes Agent** and click **Install Hermes Agent**
   (the official installer runs in the background with live progress; it takes
   several minutes). The plugin intentionally does not launch this multi-GB
   installer automatically at boot. The installer skips the Chromium browser and
   computer-use runtimes (headless server install) to save `/boot` space.
3. When it finishes, run `hermes` in a terminal or SSH session.

## WebGUI

**Settings → Utilities → Hermes Agent** provides:

- **Status** — installation/links, version (from `install-stamp.json`), model /
  provider / base URL, profile count, session count (read from `state.db`),
  gateway running/stopped (via `gateway.pid`), persistent path and `/boot` free
  space.
- **Actions** — Install, Restore Symlinks, Update, Uninstall, with live progress
  and cancel. Mutating actions are POST-only and covered by Unraid's CSRF token.
- **config.yaml editor** — all secret values (`api_key`, `password`, `token`,
  `secret`, `access_token`, `client_secret`, …) are masked as
  `"********#hN"`. The ID is stable: keep the `#hN` suffix if you move a line and
  the original value is restored on save. Type a real value to set a new
  secret. Saves are atomic, keep mode `0600`, back up the previous config to
  `persist/config-backups/` (last 5), and validate YAML fail-closed with a
  Python interpreter that has PyYAML.
- **Environment** — lists `.env` key names only; values are never displayed.
- **Log** — last action output, plugin syslog entries and debug log (rotated at
  1 MiB).

## What gets persisted

```
/boot/config/plugins/hermes-agent/persist/
  hermes-home/              -> /root/.hermes            (config.yaml, .env, auth.json,
                                                         state.db, sessions, skills,
                                                         memories, profiles, gateway)
  lib/hermes-agent/         -> /usr/local/lib/hermes-agent (git checkout; launchers in
                                                         .hermes/bin/)
  hermes-home/hermes-agent/  recognized upstream v1.x default layout (if used)
  bin/hermes*               -> legacy launchers (pre-v1.x installs)
  uv/                       -> legacy uv runtime (pre-v1.x installs)
```

At boot, `rc.hermes-agent start` (hooked from `/boot/config/go`) links
`/root/.hermes`, the checkout and the launchers into place (including the ramdisk
`~/.local/bin` wrappers and a `/etc/profile.d` PATH snippet). It only replaces
symlinks and refuses to delete real files/directories.

## Optional external persist storage

To keep `/boot` small, make `persist` a symlink to a directory on an SSD pool
and add `/boot/config/plugins/hermes-agent/storage.conf`:

```sh
ln -s /mnt/ssd/hermes-agent/persist /boot/config/plugins/hermes-agent/persist
cat > /boot/config/plugins/hermes-agent/storage.conf <<'EOF'
HA_STORAGE_UUID="<filesystem UUID from: blkid -s UUID -o value /dev/sdX>"
HA_STORAGE_MOUNTPOINT="/mnt/ssd"
HA_STORAGE_FSTYPE="btrfs"
HA_STORAGE_MOUNT_OPTIONS="noatime"
HA_STORAGE_WAIT_SECONDS="30"
EOF
```

On boot, plugin scripts wait for `HA_STORAGE_MOUNTPOINT` (normally mounted by
Unraid array start), fall back to `mount UUID=...` if needed, and fail closed if
the storage is unavailable. Free-space checks run on the persist filesystem, and
uninstall resolves the symlink and deletes the real target safely. Hermes data
then depends on that pool being mounted; scripts refuse to touch a broken link
or root-filesystem fallback.

## Gateway and profiles

`hermes-home` contains `profiles/` and the gateway state (`gateway.pid`,
`gateway_state.json`), so profiles and gateway state survive reboots. The
plugin **does not autostart** the gateway. On Unraid there is no systemd/OpenRC
service, so start it manually as a detached runtime, e.g.:

```bash
hermes gateway ensure        # starts the local gateway runtime if needed
hermes gateway status        # or: hermes gateway status --json
```

The **Update** action runs `hermes update --yes` using the persisted launcher
(1.5 GiB `/boot` preflight), restores links, and if a gateway was running before
the update and is stopped afterwards it runs `hermes gateway ensure`.

## Manage

| Action | How |
|---|---|
| Install / Update / Uninstall | WebGUI **Settings → Utilities → Hermes Agent** |
| Restore symlinks | `bash /boot/config/plugins/hermes-agent/rc.hermes-agent start` |
| Remove symlinks | `bash /boot/config/plugins/hermes-agent/rc.hermes-agent stop` |
| Re-run installer | `bash /boot/config/plugins/hermes-agent/install-hermes.sh` |
| Update | `bash /boot/config/plugins/hermes-agent/update-hermes.sh` |
| Uninstall | `bash /boot/config/plugins/hermes-agent/uninstall-hermes.sh` |
| Test | `hermes --version && hermes chat -q "hi"` |

> **Uninstall warning**: uninstall stops the gateway, saves a small backup
> (`/boot/config/hermes-agent-backup-<timestamp>.tar.gz`: config.yaml, .env,
> auth.json, SOUL.md, skills, memories, cron, plugins, profile configs — no
> state.db/node_modules/tools) and then removes all of `persist/`. For a full
> manual backup first:
> `cp -a /boot/config/plugins/hermes-agent/persist/hermes-home ~/hermes-home-backup`.

## Troubleshooting

- Boot restore log: `grep hermes-agent /var/log/syslog | tail -20`; plugin logs:
  `/boot/config/plugins/hermes-agent/debug.log` and `last_action.log`.
- `hermes: command not found` — restore symlinks:
  `bash /boot/config/plugins/hermes-agent/rc.hermes-agent start`; verify
  `ls -l /usr/local/bin/hermes` and `ls -l /root/.hermes`.
- Update/install refused for space — free space on `/boot` (check
  `df -h /boot`; remove old state snapshots/backups or run `hermes pm gc` if
  available) and retry.
- Model/provider shown `(unset)` — edit `config.yaml` in the WebGUI or run
  `hermes setup` over SSH.

## Development

Sources live in this directory:

```
hermes-agent/
  scripts/     rc.hermes-agent, hermes-storage.sh, install-hermes.sh,
               update-hermes.sh, uninstall-hermes.sh, post-install.sh,
               remove-hook.sh
  webgui/      HermesAgent.page, action.php, _helpers.php
  build.php    generates hermes-agent.plg + webgui .txz/.md5 (scripts embedded
               XML-escaped); also removes stale versioned packages
  README.md
  hermes-agent.plg / hermes-agent-<ver>-x86_64-1.{txz,md5}   (generated)
```

Build after editing (version defaults to 0.20.2 or pass it):

```bash
cd hermes-agent
php build.php 0.20.2
xmllint --noout hermes-agent.plg
# md5 file is the bare digest; verify with:
[ "$(md5sum hermes-agent-0.20.2-x86_64-1.txz | awk '{print $1}')" = "$(cat hermes-agent-0.20.2-x86_64-1.md5)" ] && echo OK
```

## License

MIT for this plugin (see [../LICENSE](../LICENSE)). Hermes Agent itself is
subject to its own upstream license/terms.
