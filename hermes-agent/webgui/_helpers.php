<?php
/**
 * Shared helpers for the Hermes Agent Unraid plugin WebGUI.
 * Loaded by HermesAgent.page (render) and action.php (AJAX endpoint).
 * Defines functions only; safe to require from both files.
 */

if (isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(404);
    exit;
}

/* --------------------------------------------------------------------------
 * Persisted layout detection
 * ------------------------------------------------------------------------ */

/** Find the persisted Hermes checkout (plugin canonical dir, then upstream default). */
function ha_detect_install_dir($persist) {
    $candidates = [
        "$persist/lib/hermes-agent",
        "$persist/hermes-home/hermes-agent",
    ];
    foreach ($candidates as $d) {
        if (is_file("$d/.hermes/bin/hermes") || is_file("$d/install-stamp.json") || is_dir("$d/.git") || is_file("$d/hermes")) {
            return $d;
        }
    }
    return null;
}

/** Launcher to execute (modern .hermes/bin launcher preferred, legacy wrapper fallback). */
function ha_launcher_path($installDir, $persist) {
    if ($installDir && is_file("$installDir/.hermes/bin/hermes")) return "$installDir/.hermes/bin/hermes";
    if (is_file("$persist/bin/hermes")) return "$persist/bin/hermes";
    return null;
}

/* --------------------------------------------------------------------------
 * config.yaml: README-style parsing, secret masking, validation
 * ------------------------------------------------------------------------ */

/** Keys whose values must never be displayed in the WebGUI. */
function ha_is_secret_key($key) {
    static $exact = [
        'api_key', 'apikey', 'api_secret', 'password', 'passwd', 'secret',
        'token', 'private_key', 'client_secret', 'access_token', 'refresh_token',
        'auth_token', 'bot_token', 'secret_key', 'access_key', 'webhook_secret',
    ];
    $k = strtolower(trim((string)$key, " \t\r\n\"'"));
    if ($k === '') return false;
    if (in_array($k, $exact, true)) return true;
    return (bool)preg_match(
        '/(^|_)(api_key|api_secret|password|passwd|private_key|client_secret|access_token|refresh_token|auth_token|bot_token|secret_key|access_key|webhook_secret)$/',
        $k
    );
}

/** True for pure environment references like ${VAR} or $VAR (not a literal secret). */
function ha_is_env_reference($value) {
    $v = trim((string)$value, " \t\r\n\"'");
    return (bool)preg_match('/^\$\{?[A-Za-z_][A-Za-z0-9_]*\}?$/', $v);
}

function ha_secret_line_match($line, &$m) {
    if (!preg_match('/^([ \t]*)([A-Za-z0-9_.-]+)([ \t]*:[ \t]*)(.*)$/', $line, $m)) return false;
    return ha_is_secret_key($m[2]);
}

function ha_should_mask_raw($raw) {
    $v = trim((string)$raw);
    if ($v === '' || $v === '~' || strtolower($v) === 'null') return false;
    if (ha_is_env_reference($v)) return false;
    return true;
}

/**
 * Replace secret values with stable placeholders ("********#hN").
 * IDs are assigned by order in the old file; they travel with the line if the
 * user moves it in the editor, so restore stays correct across reordering.
 */
function ha_mask_secrets($content) {
    $lines = preg_split('/(?<=\n)/', (string)$content);
    $n = 0;
    foreach ($lines as $idx => $line) {
        $eol = '';
        $body = $line;
        if (substr($body, -2) === "\r\n") { $eol = "\r\n"; $body = substr($body, 0, -2); }
        elseif (substr($body, -1) === "\n") { $eol = "\n"; $body = substr($body, 0, -1); }
        if (ha_secret_line_match($body, $m) && ha_should_mask_raw($m[4])) {
            $n++;
            $body = $m[1] . $m[2] . $m[3] . '"********#h' . $n . '"';
        }
        $lines[$idx] = $body . $eol;
    }
    return implode('', $lines);
}

/** Restore original secret values into edited content, matching placeholders by ID. */
function ha_restore_secrets($new, $old) {
    $new = (string)$new;
    if (preg_match('/\*{8}(?!#h\d+)/', $new)) {
        return [false, 'Found a masked value without a secret ID; retype the new secret value explicitly.'];
    }
    /* Mapping follows the same skip rules (and order) as ha_mask_secrets(). */
    $map = [];
    $n = 0;
    foreach (preg_split('/\r?\n/', (string)$old) as $line) {
        if (ha_secret_line_match($line, $m) && ha_should_mask_raw($m[4])) {
            $n++;
            $map['h' . $n] = $m[4];
        }
    }
    $unknown = [];
    $out = preg_replace_callback('/"?\*{8}#h(\d+)"?/', function ($mm) use ($map, &$unknown) {
        $id = 'h' . $mm[1];
        if (!isset($map[$id])) { $unknown[] = $id; return $mm[0]; }
        return $map[$id];
    }, $new);
    if (!empty($unknown)) {
        return [false, 'Unknown masked secret reference (' . implode(', ', array_unique($unknown)) . '). Leave secret values untouched or retype them.'];
    }
    return [true, $out];
}

function ha_yaml_scalar($raw) {
    $v = trim((string)$raw);
    if ($v === '') return '';
    if (preg_match('/^([\'"])(.*)\1(?:\s+#.*)?$/', $v, $m)) return $m[2];
    $v = preg_replace('/\s+#.*$/', '', $v);
    return trim($v, " \t\r\n'\"");
}

/** Parse model.default / model.provider / model.base_url without a YAML dependency. */
function ha_parse_model_config($configFile) {
    $res = ['model' => null, 'provider' => null, 'base_url' => null];
    if (!is_file($configFile)) return $res;
    $lines = @file($configFile, FILE_IGNORE_NEW_LINES) ?: [];
    $inModel = false;
    $baseIndent = 0;
    foreach ($lines as $line) {
        if (preg_match('/^([ \t]*)model\s*:\s*(#.*)?$/', $line, $m)) {
            $inModel = true;
            $baseIndent = strlen($m[1]);
            continue;
        }
        if (!$inModel) continue;
        if (trim($line) === '' || ltrim($line)[0] === '#') continue;
        if (preg_match('/^([ \t]*)\S/', $line, $m2) && strlen($m2[1]) <= $baseIndent) break;
        if (preg_match('/^[ \t]+default\s*:\s*(.+)$/', $line, $mm)) $res['model'] = ha_yaml_scalar($mm[1]);
        elseif (preg_match('/^[ \t]+provider\s*:\s*(.+)$/', $line, $mm)) $res['provider'] = ha_yaml_scalar($mm[1]);
        elseif (preg_match('/^[ \t]+base_url\s*:\s*(.+)$/', $line, $mm)) $res['base_url'] = ha_yaml_scalar($mm[1]);
    }
    // Modern configs may keep base_url under providers.<name>.base_url.
    if ($res['base_url'] === null && $res['provider']) {
        $inProviders = false;
        $inProv = false;
        $provIndent = 0;
        $provName = $res['provider'];
        foreach ($lines as $line) {
            if (preg_match('/^([ \t]*)providers\s*:\s*(#.*)?$/', $line, $m)) { $inProviders = true; continue; }
            if (!$inProviders) continue;
            if (trim($line) === '' || ltrim($line)[0] === '#') continue;
            if (preg_match('/^([ \t]*)\S/', $line, $m2) && strlen($m2[1]) === 0) break;
            if (preg_match('/^([ \t]+)([A-Za-z0-9_.-]+)\s*:\s*(#.*)?$/', $line, $m3)) {
                $inProv = ($m3[2] === $provName);
                $provIndent = strlen($m3[1]);
                continue;
            }
            if ($inProv && preg_match('/^([ \t]+)base_url\s*:\s*(.+)$/', $line, $m4)) {
                $res['base_url'] = ha_yaml_scalar($m4[2]);
                break;
            }
        }
    }
    return $res;
}

/** Ordered list of Python interpreters that might provide PyYAML. */
function ha_python_candidates($persist, $installDir) {
    $c = [];
    if ($installDir) {
        $c[] = "$installDir/venv/bin/python";
        $c[] = "$installDir/.venv/bin/python";
    }
    $c[] = "$persist/lib/hermes-agent/venv/bin/python";
    foreach (glob("$persist/hermes-home/installs/*/environments/*/venv/bin/python") ?: [] as $p) $c[] = $p;
    foreach (glob("$persist/hermes-home/tools/python-*/bin/python3") ?: [] as $p) $c[] = $p;
    $c[] = '/usr/bin/python3';
    return array_values(array_unique($c));
}

/** Validate YAML with an interpreter that really imports PyYAML. Fails closed. */
function ha_validate_yaml($file, $persist, $installDir) {
    $code = 'import sys; import yaml; yaml.safe_load(open(sys.argv[1], encoding="utf-8"))';
    $lastErr = '';
    $missingYaml = 0;
    foreach (ha_python_candidates($persist, $installDir) as $py) {
        if (!is_file($py) || !is_executable($py)) continue;
        $cmd = escapeshellarg($py) . ' -c ' . escapeshellarg($code) . ' ' . escapeshellarg($file) . ' 2>&1';
        $out = [];
        $rc = 0;
        @exec($cmd, $out, $rc);
        $text = trim(implode("\n", $out));
        if ($rc === 0) return [true, ''];
        if (stripos($text, 'ModuleNotFoundError') !== false || stripos($text, "No module named 'yaml'") !== false) {
            $missingYaml++;
            continue;
        }
        if (preg_match('/yaml\.|YAMLError|ScannerError|ParserError|ComposerError/', $text)) {
            return [false, $text];
        }
        $lastErr = $text;
    }
    if ($lastErr !== '') return [false, $lastErr];
    if ($missingYaml > 0) return [false, 'No Python interpreter with PyYAML found; cannot validate config.yaml' ];
    return [false, 'No Python interpreter found to validate config.yaml'];
}

/* --------------------------------------------------------------------------
 * Status helpers (pure PHP: no shell-outs on page render)
 * ------------------------------------------------------------------------ */

function ha_read_install_stamp($installDir) {
    if (!$installDir) return null;
    $path = "$installDir/install-stamp.json";
    if (!is_file($path)) return null;
    $data = json_decode((string)@file_get_contents($path), true);
    return is_array($data) ? $data : null;
}

/** Count sessions across the default home and per-profile state.db files. */
function ha_count_sessions($homeReal) {
    if (!class_exists('SQLite3')) return null;
    $dbs = [];
    if (is_file("$homeReal/state.db")) $dbs[] = "$homeReal/state.db";
    foreach (glob("$homeReal/profiles/*/state.db") ?: [] as $p) $dbs[] = $p;
    if (empty($dbs)) return null;
    $total = 0;
    $ok = false;
    foreach ($dbs as $db) {
        try {
            $h = @new SQLite3($db, SQLITE3_OPEN_READONLY);
            if (!$h) continue;
            $hasTable = @$h->querySingle("SELECT name FROM sqlite_master WHERE type='table' AND name='sessions'");
            if ($hasTable) {
                $c = @$h->querySingle("SELECT COUNT(*) FROM sessions");
                if ($c !== null && $c !== false) { $total += (int)$c; $ok = true; }
            }
            @$h->close();
        } catch (Throwable $e) {
            // Locked or unreadable database: ignore, report what we can count.
        }
    }
    return $ok ? $total : null;
}

/** Total profiles = default home + profile subdirectories. */
function ha_count_profiles($homeReal) {
    $dirs = glob("$homeReal/profiles/*", GLOB_ONLYDIR) ?: [];
    return 1 + count($dirs);
}

function ha_gateway_status($homeReal) {
    // Hermes v1.x records the live gateway in gateway_state.json; older releases
    // wrote gateway.pid instead. Prefer the state file, then fall back.
    $stateFile = "$homeReal/gateway_state.json";
    if (is_file($stateFile)) {
        $j = json_decode((string)@file_get_contents($stateFile), true);
        if (is_array($j)) {
            $pid = isset($j["pid"]) ? (int)$j["pid"] : 0;
            $state = strtolower((string)($j["gateway_state"] ?? ""));
            if ($pid > 0 && $state !== "stopped" && $state !== "startup_failed") {
                $cmd = @file_get_contents("/proc/$pid/cmdline");
                if ($cmd !== false && strpos($cmd, "hermes") !== false) {
                    return ["running" => true, "pid" => $pid];
                }
            }
            if ($pid > 0) return ["running" => false, "pid" => $pid];
        }
    }
    $pidFile = "$homeReal/gateway.pid";
    if (!is_file($pidFile)) return ["running" => false, "pid" => null];
    $j = json_decode((string)@file_get_contents($pidFile), true);
    $pid = is_array($j) && isset($j["pid"]) ? (int)$j["pid"] : 0;
    if ($pid <= 0) return ["running" => false, "pid" => null];
    $cmd = @file_get_contents("/proc/$pid/cmdline");
    if ($cmd === false) return ["running" => false, "pid" => $pid];
    $alive = (strpos($cmd, "hermes") !== false);
    return ["running" => $alive, "pid" => $pid];
}

function ha_format_bytes($bytes) {
    if ($bytes === null || $bytes === false) return null;
    $units = ['B', 'KiB', 'MiB', 'GiB', 'TiB'];
    $i = 0;
    $v = (float)$bytes;
    while ($v >= 1024 && $i < count($units) - 1) { $v /= 1024; $i++; }
    return ($i === 0 ? (string)(int)$v : number_format($v, 1)) . ' ' . $units[$i];
}

/* --------------------------------------------------------------------------
 * Log helpers
 * ------------------------------------------------------------------------ */

function ha_debug_log($path, $msg) {
    $msg = str_replace(["\r", "\n"], ' ', (string)$msg);
    if (strlen($msg) > 1000) $msg = substr($msg, 0, 1000) . '...';
    $line = '[' . date('Y-m-d H:i:s') . '] ' . $msg . "\n";
    if (@filesize($path) > 1048576) @rename($path, $path . '.old');
    @file_put_contents($path, $line, FILE_APPEND | LOCK_EX);
}

function ha_tail_lines($path, $lines = 80) {
    if (!is_file($path)) return '';
    $fp = @fopen($path, 'rb');
    if (!$fp) return '';
    $size = filesize($path);
    $lines = max(1, (int)$lines);
    $chunk = min($size, max(8192, $lines * 400));
    if ($size > $chunk) fseek($fp, $size - $chunk);
    $data = (string)fread($fp, $chunk);
    fclose($fp);
    $arr = preg_split('/\r?\n/', $data);
    if ($size > $chunk) array_shift($arr);
    return implode("\n", array_slice($arr, -$lines));
}

function ha_tail_bytes($path, $bytes = 200000) {
    if (!is_file($path)) return '';
    $fp = @fopen($path, 'rb');
    if (!$fp) return '';
    $size = filesize($path);
    $bytes = max(1, (int)$bytes);
    if ($size > $bytes) fseek($fp, $size - $bytes);
    $data = (string)fread($fp, min($size, $bytes));
    fclose($fp);
    if ($size > $bytes) $data = "...(truncated)\n" . $data;
    return $data;
}
