#!/usr/bin/env php
<?php
/**
 * Build the Unraid plugin artifacts for hermes-agent from source files:
 *   - hermes-agent.plg                    (escaped inline scripts + entity header)
 *   - hermes-agent-<ver>-x86_64-1.txz     (webgui package)
 *   - hermes-agent-<ver>-x86_64-1.md5     (bare md5 digest)
 *
 * Usage: php build.php [version]
 */
if (PHP_SAPI !== 'cli') { exit(1); }
$root = __DIR__;
$version = $argv[1] ?? '0.20.3';
if (!preg_match('/^\d+\.\d+\.\d+$/', $version)) {
    fwrite(STDERR, "usage: php build.php [x.y.z]\n");
    exit(1);
}

function fail_build($msg) { fwrite(STDERR, "build: $msg\n"); exit(1); }
function xml_escape_script($path, $version) {
    if (!is_file($path)) fail_build("missing script: $path");
    $src = file_get_contents($path);
    $src = str_replace('@@VERSION@@', $version, $src);
    return htmlspecialchars($src, ENT_XML1 | ENT_NOQUOTES, 'UTF-8');
}
function rrmdir($dir) {
    if (!is_dir($dir)) return;
    foreach (scandir($dir) ?: [] as $f) {
        if ($f === '.' || $f === '..') continue;
        $p = "$dir/$f";
        is_dir($p) && !is_link($p) ? rrmdir($p) : @unlink($p);
    }
    @rmdir($dir);
}

$scripts = [
    'rc'        => 'rc.hermes-agent',
    'storage'   => 'hermes-storage.sh',
    'install'   => 'install-hermes.sh',
    'update'    => 'update-hermes.sh',
    'uninstall' => 'uninstall-hermes.sh',
    'post'      => 'post-install.sh',
    'remove'    => 'remove-hook.sh',
];
$escaped = [];
foreach ($scripts as $key => $file) {
    $escaped[$key] = xml_escape_script("$root/scripts/$file", $version);
}

$template = <<<'PLG'
<?xml version='1.0' standalone='yes'?>

<!DOCTYPE PLUGIN [
<!ENTITY name      "hermes-agent">
<!ENTITY author    "community">
<!ENTITY version   "@@VERSION@@">
<!ENTITY pluginURL "https://raw.githubusercontent.com/qubex22/unraid-plugins/refs/heads/main/hermes-agent/hermes-agent.plg">
<!ENTITY pkgURL    "https://raw.githubusercontent.com/qubex22/unraid-plugins/refs/heads/main/hermes-agent">
<!ENTITY plgPATH   "/boot/config/plugins/&name;">
<!ENTITY plgNAME   "&name;-&version;-x86_64-1">
<!ENTITY emhttp    "/usr/local/emhttp/plugins/&name;">
]>

<PLUGIN name="&name;" author="&author;" version="&version;" pluginURL="&pluginURL;" min="6.10.0" support="https://github.com/qubex22/unraid-plugins/issues">

<CHANGES>
###&version;
- Fix: WebGUI gateway status under Hermes Agent v1.x: read gateway_state.json
  (with legacy gateway.pid fallback) so a live gateway shows Running instead of
  Stopped when Hermes no longer writes gateway.pid.
###0.20.2
- Fix: Unraid rc.local re-runs plugin POST-INSTALL before /boot/config/go
  (array/emhttpd start). POST-INSTALL now calls `rc.hermes-agent start
  --if-storage-ready`, which skips quietly while external persist storage is
  not mounted yet, and storage checks only apply when persist is a symlink.
  Avoids waiting on/mounting the pool before the array is started.
###0.20.1
- Add: optional external persist storage (e.g. an SSD pool under /mnt): make
  persist a symlink and add storage.conf (filesystem UUID + mountpoint).
  Scripts wait for/mount that filesystem before use, check free space on the
  persist filesystem, and uninstall resolves a symlink safely to delete the
  real target instead of only the link.
###0.20.0
- Rework install/persistence for current Hermes Agent v1.x layout: the official
  installer runs with --hermes-home/--dir directly onto /boot (canonical
  persist/lib/hermes-agent checkout); both legacy and new layouts are detected.
- Add: restore modern .hermes/bin launchers into /usr/local/bin and ~/.local/bin,
  recreate hermes-agent wrapper; refuse to delete real dirs/files; flock rc.
- Add: WebGUI actions are POST-only with Unraid CSRF; config editor masks all
  secret keys (api_key, password, token, secret, ...) with stable placeholder
  IDs that survive reordering; atomic saves with backups; YAML validation uses
  a real PyYAML interpreter and fails closed; sessions counted from state.db;
  gateway/profile/free-space status; version from install-stamp.json; log
  rotation; unique runner files with safe cancel and stale-run detection.
- Add: /boot free-space preflight for install/update; update runs
  'hermes update --yes' with resolved launcher and restores a running gateway;
  uninstall saves a small config/skills backup before removing persist.
- Fix: boot hook appended only when missing (no reorder/rewrite each boot);
  POST-INSTALL no longer auto-runs the multi-GB installer at boot; package md5
  checks verify files exist; checksum/upgradepkg failures abort; docs updated.
- Repo: WebGUI sources in webgui/ and scripts in scripts/; build.php generates
  the .plg and webgui .txz deterministically.
###0.19.3
- Fix: mask nested api_key values (any indentation) in config editor; never leak secrets.
- Fix: YAML validation now fails closed on parse errors (exit-code based).
###0.19.2
- Add: WebGUI page under Settings -&gt; Utilities (status, config.yaml editor with
  masked secrets, environment overview, action log + live progress for
  install/restore/update/uninstall).
- Add: update-hermes.sh (runs 'hermes update' in place on /boot, then restores symlinks).
- Add: WebGUI package (txz) verified by checksum and installed via upgradepkg.
###0.19.1
- Initial release: persistent Hermes Agent (Nous Research AI agent).
- The full install lives in &plgPATH;/persist and survives reboots.
- Self-contained: ships rc.hermes-agent (boot restore) + install/uninstall scripts.
</CHANGES>

<!-- Download WebGUI package -->
<FILE Name="&plgPATH;/&plgNAME;.txz">
<URL>&pkgURL;/&plgNAME;.txz</URL>
</FILE>

<FILE Name="&plgPATH;/&plgNAME;.md5">
<URL>&pkgURL;/&plgNAME;.md5</URL>
</FILE>

<!-- Boot-time symlink restore script -->
<FILE Name="&plgPATH;/rc.hermes-agent" Mode="0755">
<INLINE>
@@RC@@
</INLINE>
</FILE>

<!-- Optional external persist storage mount helper -->
<FILE Name="&plgPATH;/hermes-storage.sh" Mode="0644">
<INLINE>
@@STORAGE@@
</INLINE>
</FILE>

<!-- One-time install script (official installer directly onto /boot) -->
<FILE Name="&plgPATH;/install-hermes.sh" Mode="0755">
<INLINE>
@@INSTALL@@
</INLINE>
</FILE>

<!-- Update script -->
<FILE Name="&plgPATH;/update-hermes.sh" Mode="0755">
<INLINE>
@@UPDATE@@
</INLINE>
</FILE>

<!-- Uninstall script (backs up small config, removes persist) -->
<FILE Name="&plgPATH;/uninstall-hermes.sh" Mode="0755">
<INLINE>
@@UNINSTALL@@
</INLINE>
</FILE>

<!-- POST-INSTALL (also runs on every boot re-install): verify package, install
     WebGUI, restore symlinks, register with Plugins tab, maintain go hook. -->
<FILE Run="/bin/bash">
<INLINE>
@@POST@@
</INLINE>
</FILE>

<!-- REMOVE -->
<FILE Run="/bin/bash" Method="remove">
<INLINE>
@@REMOVE@@
</INLINE>
</FILE>

</PLUGIN>
PLG;

$repl = [
    '@@VERSION@@'   => $version,
    '@@RC@@'        => trim($escaped['rc'], "\n"),
    '@@STORAGE@@'   => trim($escaped['storage'], "\n"),
    '@@INSTALL@@'   => trim($escaped['install'], "\n"),
    '@@UPDATE@@'    => trim($escaped['update'], "\n"),
    '@@UNINSTALL@@' => trim($escaped['uninstall'], "\n"),
    '@@POST@@'      => trim($escaped['post'], "\n"),
    '@@REMOVE@@'    => trim($escaped['remove'], "\n"),
];
$plg = strtr($template, $repl);
$plgPath = "$root/hermes-agent.plg";
if (file_put_contents($plgPath, $plg) === false) fail_build("could not write $plgPath");

// Build webgui txz.
$webguiFiles = ['HermesAgent.page', 'action.php', '_helpers.php'];
$tmp = sys_get_temp_dir() . '/ha-build-' . bin2hex(random_bytes(4));
$dest = "$tmp/usr/local/emhttp/plugins/hermes-agent";
if (!@mkdir($dest, 0755, true)) fail_build("could not create $dest");
foreach ($webguiFiles as $f) {
    $src = "$root/webgui/$f";
    if (!is_file($src)) fail_build("missing webgui file: $src");
    if (!@copy($src, "$dest/$f")) fail_build("could not copy $f");
    @chmod("$dest/$f", 0644);
}
@chmod("$tmp/usr", 0755); @chmod("$tmp/usr/local", 0755);
@chmod("$tmp/usr/local/emhttp", 0755); @chmod("$tmp/usr/local/emhttp/plugins", 0755);
@chmod($dest, 0755);

// Remove stale artifacts of other versions.
foreach (glob("$root/hermes-agent-*-x86_64-1.txz") ?: [] as $old) {
    if (basename($old) !== "hermes-agent-$version-x86_64-1.txz") @unlink($old);
}
foreach (glob("$root/hermes-agent-*-x86_64-1.md5") ?: [] as $old) {
    if (basename($old) !== "hermes-agent-$version-x86_64-1.md5") @unlink($old);
}

$txzName = "hermes-agent-$version-x86_64-1.txz";
$txzPath = "$root/$txzName";
$cmd = 'tar --owner=root --group=root --numeric-owner --sort=name --mtime=@0 -C '
     . escapeshellarg($tmp) . ' -cJf ' . escapeshellarg($txzPath) . ' usr 2>&1';
exec($cmd, $tarOut, $tarRc);
rrmdir($tmp);
if ($tarRc !== 0 || !is_file($txzPath)) fail_build("tar failed: " . implode("\n", $tarOut));

$md5 = md5_file($txzPath);
if ($md5 === false) fail_build('could not hash txz');
$md5Name = "hermes-agent-$version-x86_64-1.md5";
if (file_put_contents("$root/$md5Name", $md5 . "\n") === false) fail_build("could not write $md5Name");

echo "Built $plgPath\n";
echo "Built $txzPath (" . filesize($txzPath) . " bytes)\n";
echo "Built $root/$md5Name ($md5)\n";
echo "Remember: chmod 0755 scripts/* and check the .plg XML before committing.\n";
