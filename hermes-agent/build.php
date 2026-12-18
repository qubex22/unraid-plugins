#!/usr/bin/env php
<?php
/**
 * Build the Unraid plugin definition for hermes-agent from the inline shell sources:
 *   - hermes-agent.plg   (XML-escaped inline rc/storage/post-install/remove scripts)
 *
 * No WebGUI package: the plugin is a persistence shim only.
 * Usage: php build.php [version]
 */
if (PHP_SAPI !== 'cli') { exit(1); }
$root = __DIR__;
$version = $argv[1] ?? '0.21.1';
if (!preg_match('/^\d+\.\d+\.\d+$/', $version)) {
    fwrite(STDERR, "usage: php build.php [x.y.z]\n");
    exit(1);
}

function fail_build($msg) { fwrite(STDERR, "build: $msg\n"); exit(1); }
function script_body($path, $version) {
    if (!is_file($path)) fail_build("missing script: $path");
    return str_replace('@@VERSION@@', $version, file_get_contents($path));
}
function xml_escape_script($path, $version) {
    return htmlspecialchars(script_body($path, $version), ENT_XML1 | ENT_NOQUOTES, 'UTF-8');
}
function script_md5($path, $version) {
    // plugin-manager compares md5_file(existing) with this MD5 attribute, then rewrites the
    // file from INLINE as trim(INLINE).PHP_EOL (see /usr/local/sbin/plugin) - match that.
    return md5(trim(script_body($path, $version)) . PHP_EOL);
}

$scripts = [
    'rc'      => 'rc.hermes-agent',
    'storage' => 'hermes-storage.sh',
    'post'    => 'post-install.sh',
    'remove'  => 'remove-hook.sh',
];
$escaped = [];
$md5s = [];
foreach ($scripts as $key => $file) {
    $escaped[$key] = xml_escape_script("$root/scripts/$file", $version);
    $md5s[$key] = script_md5("$root/scripts/$file", $version);
}

$changes = <<<'CHANGES'
###@@VERSION@@
- Fix: FILE entries for rc.hermes-agent / hermes-storage.sh now carry MD5 attributes so the
  Unraid plugin manager replaces existing copies on update (it skips existing files
  otherwise). Cleanup also removes the old nested hermes-agent.plg and *.bak leftovers.
###0.21.0
- Slim to a persistence shim: no WebGUI page/actions, no installer, no updater, no
  uninstaller. Hermes is installed and updated natively (`install.sh`, `hermes update`);
  Hermes updates need no plugin update.
- Boot restore is layout-agnostic: only /root/.hermes -> persist/hermes-home and
  /usr/local/bin/hermes{,-acp} -> the install's .hermes/bin/* are linked. The install dir
  is discovered at boot (persist/hermes-home/hermes-agent, persist/lib/hermes-agent, then
  a bounded find under persist).
- No /boot/config/go hook: rc.local runs plugin POST-INSTALL at every boot; it links now
  when persist is mounted, otherwise a single background waiter does after the pool mounts.
- POST-INSTALL removes payload of older versions (txz/md5, installer/updater/uninstaller,
  test_mask.php, verify_remote.sh, logs, WebGUI dir, legacy ramdisk links and profile.d
  snippet). REMOVE drops the shim but keeps Hermes data in persist.
###0.20.3
- Fix: WebGUI gateway status under Hermes Agent v1.x read gateway_state.json.
###0.20.2
- Fix: POST-INSTALL ran before the array mounted; skip while external persist storage is
  not mounted yet (`rc.hermes-agent start --if-storage-ready`).
###0.20.1
- Add: optional external persist storage (persist symlink + storage.conf UUID/mountpoint).
###0.20.0
- Support Hermes v1.x layout; WebGUI with CSRF, masked secrets, atomic config saves,
  installer/update/uninstall actions; external storage helpers.
###0.19.1
- Initial release: persistent Hermes Agent for Unraid on /boot.
CHANGES;
$changes = str_replace('@@VERSION@@', $version, $changes);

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
@@CHANGES@@
</CHANGES>

<!-- Boot-time link restore (symlinks only; never installs/updates/starts Hermes) -->
<FILE Name="&plgPATH;/rc.hermes-agent" Mode="0755" MD5="@@RC_MD5@@">
<INLINE>
@@RC@@
</INLINE>
</FILE>

<!-- Optional external persist storage mount helper -->
<FILE Name="&plgPATH;/hermes-storage.sh" Mode="0644" MD5="@@STORAGE_MD5@@">
<INLINE>
@@STORAGE@@
</INLINE>
</FILE>

<!-- POST-INSTALL: runs at plugin install and at every boot (rc.local plugin-install pass).
     Cleans payload of older plugin versions and defers link restore until persist mounts. -->
<FILE Run="/bin/bash">
<INLINE>
@@POST@@
</INLINE>
</FILE>

<!-- REMOVE: drop the shim; Hermes data in persist is left untouched -->
<FILE Run="/bin/bash" Method="remove">
<INLINE>
@@REMOVE@@
</INLINE>
</FILE>

</PLUGIN>
PLG;

$repl = [
    '@@VERSION@@' => $version,
    '@@CHANGES@@' => $changes,
    '@@RC_MD5@@'  => $md5s['rc'],
    '@@STORAGE_MD5@@' => $md5s['storage'],
    '@@RC@@'      => trim($escaped['rc'], "\n"),
    '@@STORAGE@@' => trim($escaped['storage'], "\n"),
    '@@POST@@'    => trim($escaped['post'], "\n"),
    '@@REMOVE@@'  => trim($escaped['remove'], "\n"),
];
$plg = strtr($template, $repl);
$plgPath = "$root/hermes-agent.plg";
if (file_put_contents($plgPath, $plg) === false) fail_build("could not write $plgPath");

echo "Built $plgPath ($version, " . strlen($plg) . " bytes)\n";
echo "Verify with: xmllint --noout hermes-agent.plg\n";
