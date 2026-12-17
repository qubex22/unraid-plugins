<?php
/**
 * Hermes Agent plugin — AJAX action endpoint.
 *
 * Security model:
 *  - Unraid's auto_prepend (webGui/include/local_prepend.php) validates the
 *    CSRF token for every POST under the webGUI (form field csrf_token or
 *    X-CSRF-Token header, then unsets it). All mutating / content-carrying
 *    actions are POST-only here; read-only polling uses GET.
 *  - Long-running operations (install / restore / update / uninstall) run in
 *    a detached runner and are tailed via the "progress" action.
 */

error_reporting(E_ALL);
ini_set('display_errors', '0'); // never leak raw errors to the browser
ini_set('log_errors', '0');
set_time_limit(30);

require_once __DIR__ . '/_helpers.php';

$bootDir     = '/boot/config/plugins/hermes-agent';
$persist     = "$bootDir/persist";
$homeReal    = "$persist/hermes-home";
$configFile  = "$homeReal/config.yaml";
$debugLog    = "$bootDir/debug.log";
$actionLog   = "$bootDir/last_action.log";
$statusFile  = "$bootDir/action.status";
$lockFile    = "$bootDir/action.lock";
$runnerStore = "$bootDir/action.runner";
$pidFile     = "$bootDir/action.pid";
$backupDir   = "$bootDir/config-backups";

/* --------------------------------------------------------------------------
 * Response + logging helpers
 * ------------------------------------------------------------------------ */

function ha_json($arr, $code = 200) {
    if (!headers_sent()) {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
    }
    $flags = JSON_UNESCAPED_SLASHES;
    if (defined('JSON_INVALID_UTF8_SUBSTITUTE')) $flags |= JSON_INVALID_UTF8_SUBSTITUTE;
    $out = json_encode($arr, $flags);
    if ($out === false) $out = json_encode(['ok' => false, 'error' => 'JSON encoding failed']);
    echo $out;
    exit;
}

function ha_fail($msg, $code = 500) {
    ha_debug_log($GLOBALS['debugLog'], 'FAIL: ' . $msg);
    ha_json(['ok' => false, 'error' => $msg], $code);
}

function ha_write_status($path, $content) {
    $tmp = $path . '.tmp.' . getmypid();
    if (@file_put_contents($tmp, $content, LOCK_EX) !== false && @rename($tmp, $path)) return;
    @unlink($tmp);
    @file_put_contents($path, $content, LOCK_EX);
}

function ha_pid_is_runner($pid, $runnerPath) {
    $pid = (int)$pid;
    if ($pid <= 0 || !is_dir("/proc/$pid")) return false;
    if ($runnerPath === '') return false;
    $cmd = @file_get_contents("/proc/$pid/cmdline");
    if ($cmd === false) return false;
    return strpos($cmd, basename($runnerPath)) !== false;
}

$haInErrorHandler = false;
set_error_handler(function ($no, $str, $file, $line) use (&$haInErrorHandler) {
    if (!(error_reporting() & $no)) return true; // @-suppressed
    if ($haInErrorHandler) return true;
    $haInErrorHandler = true;
    ha_debug_log($GLOBALS['debugLog'], "PHP error [$no]: $str at $file:$line");
    $haInErrorHandler = false;
    return true;
});
set_exception_handler(function ($e) {
    ha_debug_log($GLOBALS['debugLog'], 'EXCEPTION: ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());
    ha_fail('Server exception: ' . $e->getMessage(), 500);
});

/* --------------------------------------------------------------------------
 * Request validation
 * ------------------------------------------------------------------------ */

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
foreach (['action', 'name', 'content'] as $k) {
    if (array_key_exists($k, $_GET) && !is_string($_GET[$k])) ha_fail("Invalid parameter: $k", 400);
    if (array_key_exists($k, $_POST) && !is_string($_POST[$k])) ha_fail("Invalid parameter: $k", 400);
}
$action = (string)($_POST['action'] ?? $_GET['action'] ?? '');

$postOnly = ['validate_config', 'save_config', 'start', 'cancel'];
if (in_array($action, $postOnly, true) && $method !== 'POST') {
    ha_fail('This action requires POST.', 405);
}

$validActions = ['validate_config', 'save_config', 'get_log', 'start', 'progress', 'cancel'];
if ($action === '' || !in_array($action, $validActions, true)) {
    ha_fail($action === '' ? 'No action specified' : "Unknown action: $action", 400);
}

/*
 * CSRF defense in depth.
 * Unraid's auto_prepend (local_prepend.php) validates POST csrf_token and then
 * unsets it; $var is populated whenever that core check ran. If the token is
 * still present (e.g. prepend not active) validate it ourselves against
 * var.ini; if neither happened, fail closed on POST.
 */
if ($method === 'POST') {
    $coreCsrf = isset($var) && is_array($var)
        && isset($var['csrf_token']) && is_string($var['csrf_token']) && $var['csrf_token'] !== '';
    $submitted = $_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);
    $valid = $coreCsrf ? $var['csrf_token'] : null;
    if ($submitted !== null) {
        if ($valid === null) {
            $ini = @parse_ini_file('/var/local/emhttp/var.ini');
            if (is_array($ini) && isset($ini['csrf_token']) && is_string($ini['csrf_token'])) {
                $valid = $ini['csrf_token'];
            }
        }
        if (!is_string($submitted) || $valid === null || $valid === '' || !hash_equals($valid, $submitted)) {
            ha_fail('Invalid CSRF token', 403);
        }
    } elseif (!$coreCsrf) {
        ha_fail('CSRF validation unavailable', 403);
    }
}

try {
    switch ($action) {

        /* ---- validate config.yaml (no write) ---- */
        case 'validate_config': {
            $content = (string)($_POST['content'] ?? '');
            if ($content === '') ha_fail('Empty content', 400);
            if (strlen($content) > 2 * 1024 * 1024) ha_fail('Config content too large', 413);
            $tmp = tempnam(sys_get_temp_dir(), 'hermes-cfg-');
            if ($tmp === false) ha_fail('Could not create temp file');
            @chmod($tmp, 0600);
            if (@file_put_contents($tmp, $content) === false) {
                @unlink($tmp);
                ha_fail('Could not write temp file');
            }
            $installDir = ha_detect_install_dir($persist);
            list($ok, $err) = ha_validate_yaml($tmp, $persist, $installDir);
            @unlink($tmp);
            if (!$ok) ha_fail('Invalid YAML: ' . $err, 400);
            ha_json(['ok' => true]);
            break;
        }

        /* ---- save config.yaml (secret placeholders restored, atomic write) ---- */
        case 'save_config': {
            $content = (string)($_POST['content'] ?? '');
            if ($content === '') ha_fail('Empty content', 400);
            if (strlen($content) > 2 * 1024 * 1024) ha_fail('Config content too large', 413);

            $dir = dirname($configFile);
            if (!is_dir($dir)) ha_fail('Hermes home directory not found; install Hermes Agent first.');

            $lock = @fopen($configFile . '.lock', 'c');
            if (!$lock) ha_fail('Could not open config lock');
            if (!flock($lock, LOCK_EX)) { fclose($lock); ha_fail('Could not lock config file', 503); }

            $old = is_file($configFile) ? (string)@file_get_contents($configFile) : '';
            list($okRestore, $restored) = ha_restore_secrets($content, $old);
            if (!$okRestore) ha_fail('Secret restore failed: ' . $restored, 400);

            $tmp = tempnam($dir, '.config-');
            if ($tmp === false) ha_fail('Could not create temp config file');
            if (realpath(dirname($tmp)) !== realpath($dir)) {
                @unlink($tmp);
                ha_fail('Could not create temp config file in config directory');
            }
            @chmod($tmp, 0600);
            $fp = @fopen($tmp, 'wb');
            if (!$fp) { @unlink($tmp); ha_fail('Could not write temp config file'); }
            $written = fwrite($fp, $restored);
            if ($written === false || $written !== strlen($restored)) {
                fclose($fp); @unlink($tmp); ha_fail('Short write to temp config file');
            }
            fflush($fp);
            if (function_exists('fsync')) @fsync($fp);
            fclose($fp);

            $installDir = ha_detect_install_dir($persist);
            list($ok, $err) = ha_validate_yaml($tmp, $persist, $installDir);
            if (!$ok) { @unlink($tmp); ha_fail('Invalid YAML: ' . $err, 400); }

            $backupPath = null;
            if ($old !== '' && is_file($configFile)) {
                if (!is_dir($backupDir)) @mkdir($backupDir, 0700, true);
                $backupPath = $backupDir . '/config-' . date('Ymd-His') . '.yaml';
                if (@copy($configFile, $backupPath)) {
                    @chmod($backupPath, 0600);
                } else {
                    $backupPath = null;
                }
                $backs = glob($backupDir . '/config-*.yaml') ?: [];
                sort($backs);
                while (count($backs) > 5) { @unlink(array_shift($backs)); }
            }

            if (!@rename($tmp, $configFile)) { @unlink($tmp); ha_fail('Could not finalize config file'); }
            @chmod($configFile, 0600);
            ha_debug_log($debugLog, 'save_config: written ' . strlen($restored) . ' bytes' . ($backupPath ? '; backup ' . basename($backupPath) : ''));
            ha_json(['ok' => true]);
            break;
        }

        /* ---- combined log view ---- */
        case 'get_log': {
            $syslog = shell_exec("timeout 5 grep -i 'hermes' /var/log/syslog 2>/dev/null | tail -n 80") ?? '';
            $debug  = ha_tail_lines($debugLog, 80);
            $act    = ha_tail_lines($actionLog, 80);
            ha_json(['ok' => true, 'syslog' => $syslog, 'debug' => $debug, 'action' => $act]);
            break;
        }

        /* ---- start a background action ---- */
        case 'start': {
            $name = (string)($_POST['name'] ?? '');
            $allowed = ['install', 'restore', 'update', 'uninstall'];
            if (!in_array($name, $allowed, true)) ha_fail('Invalid action name.', 400);

            $map = [
                'install'   => ["$bootDir/install-hermes.sh", ''],
                'restore'   => ["$bootDir/rc.hermes-agent", 'start'],
                'update'    => ["$bootDir/update-hermes.sh", ''],
                'uninstall' => ["$bootDir/uninstall-hermes.sh", ''],
            ];
            list($script, $args) = $map[$name];
            if (!is_file($script)) ha_fail("Script not found: $script — reinstall the plugin.");

            $lock = @fopen($lockFile, 'c');
            if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
                if ($lock) fclose($lock);
                ha_fail('Another action is already running. Wait for it or cancel first.', 409);
            }

            // Refuse if a previous runner is still alive; treat stale status as dead.
            $cur = is_file($statusFile) ? trim((string)@file_get_contents($statusFile)) : '';
            if (strpos($cur, 'RUNNING:') === 0) {
                $alive = false;
                if (preg_match('/^RUNNING:[^:]+:(\d+)$/', $cur, $m)) {
                    $oldPid = (int)$m[1];
                    if (is_dir("/proc/$oldPid")) {
                        $cmd = @file_get_contents("/proc/$oldPid/cmdline");
                        $alive = ($cmd !== false && strpos($cmd, 'hermes-runner') !== false);
                    }
                } else {
                    $age = time() - (int)@filemtime($statusFile);
                    $alive = ($age < 15);
                }
                if ($alive) {
                    flock($lock, LOCK_UN); fclose($lock);
                    ha_fail("Another action is already running ($cur). Wait for it or cancel first.", 409);
                }
            }

            // Clean up a previous runner script (validated name only).
            $oldRunner = is_file($runnerStore) ? trim((string)@file_get_contents($runnerStore)) : '';
            if ($oldRunner !== '' && dirname($oldRunner) === sys_get_temp_dir()
                && preg_match('/^hermes-runner-[0-9a-f]{16}\.sh$/', basename($oldRunner)) && is_file($oldRunner)) {
                @unlink($oldRunner);
            }

            $tmpDir = sys_get_temp_dir();
            $runnerSh = '';
            $fh = false;
            for ($i = 0; $i < 3 && !$fh; $i++) {
                $candidate = $tmpDir . '/hermes-runner-' . bin2hex(random_bytes(8)) . '.sh';
                $fh = @fopen($candidate, 'x');
                if ($fh) $runnerSh = $candidate;
            }
            if (!$fh) {
                flock($lock, LOCK_UN); fclose($lock);
                ha_fail('Could not create runner script.');
            }
            @chmod($runnerSh, 0700);

            // Build the runner with single-quoted PHP strings so shell $RC/$$ stay intact.
            $runner = "#!/bin/bash\n";
            $runner .= "umask 077\n";
            $runner .= 'echo $$ > ' . escapeshellarg($pidFile) . "\n";
            $runner .= 'S=' . escapeshellarg($statusFile) . "\n";
            $runner .= 'echo "RUNNING:' . $name . ':$$" > "$S.tmp" && mv -f "$S.tmp" "$S"' . "\n";
            $runner .= 'logger -t hermes-agent "action ' . $name . ' started" 2>/dev/null || true' . "\n";
            $runner .= 'bash ' . escapeshellarg($script) . ($args !== '' ? ' ' . escapeshellarg($args) : '')
                     . ' > ' . escapeshellarg($actionLog) . ' 2>&1' . "\n";
            $runner .= 'RC=$?' . "\n";
            $runner .= 'echo "DONE:$RC:' . $name . '" > "$S.tmp" && mv -f "$S.tmp" "$S"' . "\n";
            $runner .= 'logger -t hermes-agent "action ' . $name . ' finished exit $RC" 2>/dev/null || true' . "\n";

            if (fwrite($fh, $runner) === false) {
                fclose($fh); @unlink($runnerSh);
                flock($lock, LOCK_UN); fclose($lock);
                ha_fail('Could not write runner script.');
            }
            fclose($fh);
            @file_put_contents($runnerStore, $runnerSh, LOCK_EX);
            @unlink($pidFile);
            ha_write_status($statusFile, "RUNNING:$name");
            @file_put_contents($actionLog, '');

            $launch = 'setsid bash ' . escapeshellarg($runnerSh) . ' > /dev/null 2>&1 & echo $!';
            $pid = trim((string)@shell_exec($launch));
            flock($lock, LOCK_UN); fclose($lock);

            ha_debug_log($debugLog, "started $name script=$script");
            ha_json(['ok' => true, 'action' => $name, 'pid' => ctype_digit($pid) ? (int)$pid : null]);
            break;
        }

        /* ---- poll progress (read-only) ---- */
        case 'progress': {
            $status = is_file($statusFile) ? trim((string)@file_get_contents($statusFile)) : 'IDLE';
            $running = (strpos($status, 'RUNNING:') === 0);
            $stale = false;
            $cancelled = (strpos($status, 'CANCELLED') === 0);
            if ($running && preg_match('/^RUNNING:[^:]+:(\d+)$/', $status, $m)) {
                $pid = (int)$m[1];
                if ($pid > 0 && !is_dir("/proc/$pid")) {
                    usleep(50000);
                    $status2 = is_file($statusFile) ? trim((string)@file_get_contents($statusFile)) : 'IDLE';
                    if ($status2 === $status) {
                        $running = false;
                        $stale = true;
                    } else {
                        $status = $status2;
                        $running = (strpos($status, 'RUNNING:') === 0);
                        $cancelled = (strpos($status, 'CANCELLED') === 0);
                    }
                }
            } elseif ($running) {
                $age = time() - (int)@filemtime($statusFile);
                if ($age > 30) { $running = false; $stale = true; }
            }
            $exit = null;
            if (preg_match('/^DONE:(\d+):(.+)$/', $status, $m)) $exit = (int)$m[1];
            $log = ha_tail_bytes($actionLog, 200000);
            ha_json([
                'ok' => true, 'status' => $status, 'running' => $running, 'stale' => $stale,
                'cancelled' => $cancelled, 'exit' => $exit, 'log' => $log,
            ]);
            break;
        }

        /* ---- cancel a running action ---- */
        case 'cancel': {
            $lock = @fopen($lockFile, 'c');
            if ($lock) flock($lock, LOCK_EX | LOCK_NB);
            $cur = is_file($statusFile) ? trim((string)@file_get_contents($statusFile)) : '';
            $pid = 0;
            if (preg_match('/^RUNNING:[^:]+:(\d+)$/', $cur, $m)) {
                $pid = (int)$m[1];
            } elseif (strpos($cur, 'RUNNING:') === 0 && is_file($pidFile)) {
                $p = trim((string)@file_get_contents($pidFile));
                if (ctype_digit($p)) $pid = (int)$p;
            }
            $runnerPath = is_file($runnerStore) ? trim((string)@file_get_contents($runnerStore)) : '';
            $cancelled = false;
            if ($pid > 0 && ha_pid_is_runner($pid, $runnerPath)) {
                @shell_exec('kill -TERM -- -' . $pid . ' 2>/dev/null');
                for ($i = 0; $i < 20; $i++) {
                    usleep(100000);
                    if (!is_dir("/proc/$pid")) break;
                }
                if (is_dir("/proc/$pid")) @shell_exec('kill -KILL -- -' . $pid . ' 2>/dev/null');
                $cancelled = true;
            }
            if (strpos($cur, 'RUNNING:') === 0 || $cancelled) {
                ha_write_status($statusFile, 'CANCELLED');
                @file_put_contents($actionLog, "<<< cancelled by user >>>\n", FILE_APPEND);
            }
            if ($runnerPath !== '' && dirname($runnerPath) === sys_get_temp_dir()
                && preg_match('/^hermes-runner-[0-9a-f]{16}\.sh$/', basename($runnerPath)) && is_file($runnerPath)) {
                @unlink($runnerPath);
            }
            if ($lock) { flock($lock, LOCK_UN); fclose($lock); }
            ha_debug_log($debugLog, 'cancel: pid=' . $pid . ' cancelled=' . ($cancelled ? '1' : '0'));
            ha_json(['ok' => true, 'cancelled' => $cancelled]);
            break;
        }

        default:
            ha_fail('No action specified', 400);
    }
} catch (Throwable $e) {
    ha_fail('Error: ' . $e->getMessage());
}
