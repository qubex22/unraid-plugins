# Hermes Agent plugin for Unraid — persistence shim

Minimal Unraid plugin for a **native** [Hermes Agent](https://hermes-agent.nousresearch.com)
install. It does one thing: after Unraid wipes its ramdisk at boot, it recreates the two
symlinks that make a Hermes install persisted on `/boot`/a pool usable again.

It deliberately does **not** install, update, configure or start Hermes, ships **no WebGUI
page**, no PHP, no packages, and does not edit `/boot/config/go`. Hermes is installed and
updated with its own tools (`install.sh`, `hermes update`); a Hermes update never requires
a plugin update.

## What it does at boot

Unraid's `/etc/rc.d/rc.local` runs `plugin install` on every `.plg` in `/boot/config/plugins`
at each boot → this plugin's POST-INSTALL runs. It cleans payload left by older plugin
versions, then calls `rc.hermes-agent start --background-if-needed`:

```
/root/.hermes               -> <persist>/hermes-home                 (HERMES_HOME)
/usr/local/bin/hermes       -> <install>/.hermes/bin/hermes
/usr/local/bin/hermes-acp   -> <install>/.hermes/bin/hermes-acp      (if present)
```

If `persist` is a symlink to a pool (e.g. `/mnt/ssd/...`) the pool is normally not mounted
yet when POST-INSTALL runs; a single background waiter (up to 30 min, flock-guarded) waits
for it and then links. With storage already mounted the links are made immediately.

`rc.hermes-agent` never deletes a real file or directory, keeps an existing Hermes wrapper
script (upstream installers may replace symlinks with wrappers), and only removes symlinks
it owns on `stop`. It does not manage the gateway; start it with `hermes gateway ensure`
or your own boot/cron hook.

## Where Hermes lives

Default layout (`persist` = `/boot/config/plugins/hermes-agent/persist`, or the target of
its symlink for external storage):

```
persist/hermes-home/              HERMES_HOME: config.yaml, .env, memory, skills, profiles,
                                  state.db, logs, tools/ (managed Python/node runtimes)
persist/lib/hermes-agent/         git checkout + .hermes/bin/{hermes,hermes-acp}   (this host)
persist/hermes-home/hermes-agent/ upstream default install dir (also discovered)
```

Install-dir discovery at boot: `hermes-home/hermes-agent`, `lib/hermes-agent`, then a
bounded `find` under `persist` for `*/.hermes/bin/hermes`. That is what makes the shim
survive Hermes layout changes without plugin edits.

## Install (one time)

1. Unraid WebGUI → **Plugins → Install Plugin** →

   ```
   https://raw.githubusercontent.com/qubex22/unraid-plugins/refs/heads/main/hermes-agent/hermes-agent.plg
   ```

   (Nothing happens until Hermes exists; the plugin is just the shim. Existing installs
   from plugin ≤ 0.20.3 keep working — their old payload is cleaned automatically.)

2. Install Hermes natively (Unraid root, persist mounted; needs ~8 GiB on the persist
   filesystem, it is multi-GB):

   ```bash
   curl -fsSL https://hermes-agent.nousresearch.com/install.sh -o /tmp/hermes-install.sh
   bash /tmp/hermes-install.sh --non-interactive --skip-browser --skip-computer-use \
     --no-gateway-service \
     --hermes-home /boot/config/plugins/hermes-agent/persist/hermes-home \
     --dir /boot/config/plugins/hermes-agent/persist/lib/hermes-agent
   bash /boot/config/plugins/hermes-agent/rc.hermes-agent start
   hermes --version
   ```

   Skipping browser/computer-use keeps the install small (add them later if needed).
   Re-running the installer to upgrade/reinstall is fine; it is the upstream one.

## Update / maintain

```bash
hermes update --check        # is a new release available
hermes update                # native in-place update of checkout + tools
```

Nothing to do on the plugin side. Only if upstream ever moved the launcher out of the
paths listed above would `rc.hermes-agent` need a look (`bash rc.hermes-agent start`
prints what it linked). Gateway/profile/session management is all Hermes CLI
(`hermes gateway status|ensure|restart`, `hermes profile list`, …).

## Optional: persist on an SSD pool

If `persist` is a symlink (keeps `/boot` small), create
`/boot/config/plugins/hermes-agent/storage.conf`:

```sh
HA_STORAGE_UUID="<filesystem UUID from: blkid -s UUID -o value /dev/sdX>"
HA_STORAGE_MOUNTPOINT="/mnt/ssd"
HA_STORAGE_FSTYPE="btrfs"
HA_STORAGE_MOUNT_OPTIONS="noatime"
HA_STORAGE_WAIT_SECONDS="30"
```

`hermes-storage.sh` (sourced by rc) waits for the mountpoint during rc start; the boot
POST-INSTALL path uses the background waiter instead. `hermes_prepare_persist` refuses to
fall back to the root filesystem.

## Uninstall

Unraid **Plugins → Hermes Agent → Remove** (or `plugin remove hermes-agent.plg`):
removes the symlinks, legacy left-overs and any old `/boot/config/go` hook line.
**Hermes data in `persist` is kept.** To remove Hermes as well:
`rm -rf /boot/config/plugins/hermes-agent/persist` (consider `hermes backup` first).

## Troubleshooting

- `hermes: command not found` → `bash /boot/config/plugins/hermes-agent/rc.hermes-agent start`;
  check `ls -l /root/.hermes /usr/local/bin/hermes /usr/local/bin/hermes-acp`.
- Nothing happened at boot → `grep hermes-agent /var/log/syslog` (messages tagged
  `[hermes-agent]` via logger); confirm `/mnt/ssd` (or your pool) got mounted and
  `storage.conf` matches; rerun rc start manually.
- Storage not mounted → service log line `external persist storage unavailable`; array/pool
  must start first (the background waiter waits for it after boot).
- `hermes update` failed → that is upstream's updater; plugin is not involved. Check
  free space on the persist filesystem and `hermes doctor`.

## Development

```
hermes-agent/
  scripts/rc.hermes-agent      boot link restore (start/stop; HA_* env overrides for tests)
  scripts/hermes-storage.sh    optional external persist storage helper
  scripts/post-install.sh      POST-INSTALL (cleanup + deferred link restore)
  scripts/remove-hook.sh       REMOVE (drop shim; keeps persist)
  build.php                    generates hermes-agent.plg (inline XML-escaped scripts)
  hermes-agent.plg             generated plugin definition
```

Build (no txz/md5/assets any more):

```bash
cd hermes-agent && php build.php 0.21.0 && xmllint --noout hermes-agent.plg
```

Sandbox test of rc without touching the live system: run with `HA_PERSIST`, `HA_ROOT_HOME`,
`HA_BIN`, `HA_LOCK_FILE` pointing into a temp tree whose `persist` is a real directory.

Community plugin, not affiliated with Nous Research or Lime Technology; upstream docs
never mention Unraid.
