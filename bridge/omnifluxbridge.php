<?php
/**
 * OmniFlux Bridge (omnifluxbridge.php)
 *
 * A zero-friction, single-file Apache-to-OmniFlux process manager and reverse proxy.
 * Works in both VirtualHost and .htaccess (shared hosting) environments without
 * requiring pm2, Passenger, or systemd.
 */

declare(strict_types=1);

// -----------------------------------------------------------------------------
// 1. Configuration (via Apache SetEnv)
// -----------------------------------------------------------------------------

function bridge_env(string $name, string $default = ''): string
{
    $candidates = [
        getenv($name),
        $_SERVER[$name] ?? null,
        $_SERVER['REDIRECT_' . $name] ?? null,
    ];
    foreach ($candidates as $val) {
        if ($val !== false && $val !== null && $val !== '') {
            return (string) $val;
        }
    }
    return $default;
}

function bridge_bool(string $val): bool
{
    return in_array(strtolower(trim($val)), ['1', 'true', 'yes', 'on'], true);
}

function bridge_resolve_app_path(string $appPath, string $appCwd): string
{
    if ($appPath === '' || $appPath[0] === '/' || preg_match('/^[A-Za-z]:[\\\\\/]/', $appPath)) {
        return $appPath;
    }

    $searchRoots = [];
    if ($appCwd !== '') {
        $searchRoots[] = rtrim($appCwd, '/');
    }
    $docRoot = $_SERVER['DOCUMENT_ROOT'] ?? '';
    if ($docRoot !== '') {
        $docRoot = rtrim($docRoot, '/');
        $searchRoots[] = $docRoot;
        $searchRoots[] = dirname($docRoot);
    }
    $searchRoots[] = __DIR__;
    $searchRoots[] = dirname(__DIR__);

    foreach (array_unique($searchRoots) as $root) {
        $candidate = $root . '/' . ltrim($appPath, './');
        if (is_file($candidate)) {
            return realpath($candidate) ?: $candidate;
        }
        $direct = $root . '/' . $appPath;
        if (is_file($direct)) {
            return realpath($direct) ?: $direct;
        }
    }

    return $appPath;
}

$appPath        = bridge_env('OMNIFLUX_APP');
$nodePath       = bridge_env('OMNIFLUX_NODE');
$fixedPort      = bridge_env('OMNIFLUX_PORT');
$appCwd         = bridge_env('OMNIFLUX_CWD');
$customLog      = bridge_env('OMNIFLUX_LOG');
$debugMode      = bridge_bool(bridge_env('OMNIFLUX_DEBUG', '0'));
$startupTimeout = max(1, (int) bridge_env('OMNIFLUX_STARTUP_TIMEOUT', '10'));
$requestTimeout = max(1, (int) bridge_env('OMNIFLUX_REQUEST_TIMEOUT', '60'));

$appPath = bridge_resolve_app_path($appPath, $appCwd);

// -----------------------------------------------------------------------------
// 2. Runtime Paths & Logging
// -----------------------------------------------------------------------------

$tmpDir = rtrim(sys_get_temp_dir(), '/');
$safeDir = preg_replace('/[^a-zA-Z0-9_-]/', '_', basename(dirname($appPath ?: __DIR__)));
$safeApp = preg_replace('/[^a-zA-Z0-9_-]/', '_', pathinfo($appPath ?: 'app', PATHINFO_FILENAME));
$hash = substr(md5($appPath ?: __FILE__), 0, 8);
$prefix = $tmpDir . '/omniflux_' . $safeDir . '_' . $safeApp . '_' . $hash;

$lockFile  = $prefix . '.lock';
$pidFile   = $prefix . '.pid';
$portFile  = $prefix . '.port';
$metaFile  = $prefix . '.meta';
$hookFile  = $tmpDir . '/omniflux_listen_hook.js';
$logFile   = $prefix . '.log';

if ($customLog !== '') {
    $logDir = dirname($customLog);
    if ((file_exists($customLog) && is_writable($customLog)) || (!file_exists($customLog) && is_dir($logDir) && is_writable($logDir))) {
        $logFile = $customLog;
    }
}

function bridge_log(string $logFile, string $layer, string $message): void
{
    $ts = date('Y-m-d H:i:s');
    $line = "[$ts] [$layer] $message\n";
    @file_put_contents($logFile, $line, FILE_APPEND | LOCK_EX);
}

function bridge_read_log_tail(string $logFile, int $lines = 60): string
{
    if (!is_file($logFile) || !is_readable($logFile)) {
        return '(Log file not available: ' . $logFile . ')';
    }
    $content = @file($logFile, FILE_IGNORE_NEW_LINES);
    if ($content === false) {
        return '(Unable to read log file: ' . $logFile . ')';
    }
    return implode("\n", array_slice($content, -$lines));
}

function bridge_render_error(
    bool $debugMode,
    int $statusCode,
    string $layer,
    string $title,
    string $detail,
    array $context,
    string $logFile
): void {
    http_response_code($statusCode);
    bridge_log($logFile, $layer, $title . ' - ' . $detail);

    if (!$debugMode) {
        header('Content-Type: text/plain; charset=utf-8');
        echo $statusCode === 502 ? "502 Bad Gateway\n" : "500 Internal Server Error\n";
        exit;
    }

    header('Content-Type: text/html; charset=utf-8');
    $user = function_exists('posix_geteuid') && function_exists('posix_getpwuid')
        ? (posix_getpwuid(posix_geteuid())['name'] ?? (string) posix_geteuid())
        : get_current_user();
    $logTail = bridge_read_log_tail($logFile, 80);

    $e = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    echo "<!DOCTYPE html><html><head><meta charset=\"utf-8\"><title>OmniFlux Bridge Error</title>";
    echo "<style>body{font-family:system-ui,-apple-system,sans-serif;background:#0f172a;color:#e2e8f0;margin:0;padding:24px;line-height:1.5}";
    echo ".card{max-width:960px;margin:0 auto;background:#1e293b;border:1px solid #334155;border-radius:10px;padding:20px}";
    echo ".badge{display:inline-block;background:#dc2626;color:#fff;font-weight:700;font-size:12px;padding:3px 8px;border-radius:4px;margin-right:8px}";
    echo "h1{margin:8px 0 12px;font-size:20px;color:#f8fafc}pre{background:#020617;border:1px solid #334155;border-radius:8px;padding:14px;overflow:auto;font-size:13px;color:#cbd5e1}";
    echo "table{width:100%;border-collapse:collapse;margin:12px 0;font-size:13px}td{padding:6px 8px;border-bottom:1px solid #334155;vertical-align:top}";
    echo "td:first-child{width:180px;color:#94a3b8;font-weight:600}</style></head><body><div class=\"card\">";
    echo "<span class=\"badge\">" . $e($layer) . "</span><h1>" . $e($title) . "</h1>";
    echo "<p>" . $e($detail) . "</p><table>";
    echo "<tr><td>Running User</td><td><code>" . $e($user) . "</code></td></tr>";
    echo "<tr><td>Log File</td><td><code>" . $e($logFile) . "</code></td></tr>";
    foreach ($context as $k => $v) {
        echo "<tr><td>" . $e((string) $k) . "</td><td><code>" . $e((string) $v) . "</code></td></tr>";
    }
    echo "</table><h3>Recent Log Output</h3><pre>" . $e($logTail) . "</pre></div></body></html>";
    exit;
}

// -----------------------------------------------------------------------------
// 3. Validate Environment & Dependencies
// -----------------------------------------------------------------------------

if ($appPath === '') {
    bridge_render_error(
        $debugMode,
        500,
        'BRIDGE',
        'Missing OMNIFLUX_APP configuration',
        'SetEnv OMNIFLUX_APP must point to your compiled OmniFlux .js file or executable binary.',
        ['PHP_SAPI' => PHP_SAPI],
        $logFile
    );
}

if (!is_file($appPath)) {
    bridge_render_error(
        $debugMode,
        500,
        'BRIDGE',
        'Application file not found',
        'The configured OMNIFLUX_APP path does not exist or is not accessible.',
        ['OMNIFLUX_APP' => $appPath],
        $logFile
    );
}

if (!function_exists('curl_init')) {
    bridge_render_error(
        $debugMode,
        500,
        'BRIDGE',
        'PHP cURL extension is required',
        'Install or enable php-curl so the bridge can proxy HTTP requests to OmniFlux.',
        ['OMNIFLUX_APP' => $appPath],
        $logFile
    );
}

function bridge_is_node_script(string $path): bool
{
    if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'js') {
        return true;
    }
    $fp = @fopen($path, 'rb');
    if ($fp === false) {
        return false;
    }
    $firstLine = fgets($fp, 256);
    fclose($fp);
    return $firstLine !== false && str_starts_with($firstLine, '#!') && str_contains(strtolower($firstLine), 'node');
}

$cwd = $appCwd !== '' ? $appCwd : dirname($appPath);
$isJsFile = bridge_is_node_script($appPath);

if ($isJsFile && $nodePath === '') {
    foreach (['/usr/bin/node', '/usr/local/bin/node'] as $candidate) {
        if (is_executable($candidate)) {
            $nodePath = $candidate;
            break;
        }
    }
    if ($nodePath === '') {
        $nodePath = 'node';
    }
}

// -----------------------------------------------------------------------------
// 4. Process Lifecycle Helpers
// -----------------------------------------------------------------------------

function bridge_is_pid_alive(int $pid): bool
{
    if ($pid <= 0) {
        return false;
    }
    if (function_exists('posix_kill')) {
        return @posix_kill($pid, 0);
    }
    return is_dir('/proc/' . $pid);
}

function bridge_kill_pid(int $pid): void
{
    if ($pid <= 0 || !bridge_is_pid_alive($pid)) {
        return;
    }
    if (function_exists('posix_kill')) {
        @posix_kill($pid, 15); // SIGTERM
        usleep(250000);
        if (bridge_is_pid_alive($pid)) {
            @posix_kill($pid, 9); // SIGKILL
        }
    } else {
        @exec('kill -TERM ' . $pid . ' >/dev/null 2>&1');
        usleep(250000);
        if (bridge_is_pid_alive($pid)) {
            @exec('kill -KILL ' . $pid . ' >/dev/null 2>&1');
        }
    }
}

function bridge_is_port_open(int $port): bool
{
    if ($port <= 0) {
        return false;
    }
    $fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.25);
    if ($fp !== false) {
        fclose($fp);
        return true;
    }
    return false;
}

function bridge_current_fingerprint(string $appPath, string $cwd): string
{
    $appMtime = (string) (@filemtime($appPath) ?: 0);
    $restartFile = rtrim($cwd, '/') . '/restart.txt';
    $restartMtime = is_file($restartFile) ? (string) (@filemtime($restartFile) ?: 0) : '0';
    return $appMtime . ':' . $restartMtime;
}

function bridge_ensure_hook_file(string $hookFile): void
{
    $hookCode = <<<'JS'
const fs = require('fs');
const http = require('http');
const portFile = process.env.OMNIFLUX_PORT_FILE;
const fixedPort = process.env.OMNIFLUX_FIXED_PORT;
if (portFile || fixedPort) {
  const origListen = http.Server.prototype.listen;
  http.Server.prototype.listen = function (...args) {
    const cb = typeof args[args.length - 1] === 'function' ? args.pop() : null;
    const targetPort = fixedPort ? Number(fixedPort) : 0;
    return origListen.call(this, targetPort, '127.0.0.1', () => {
      try {
        if (portFile) {
          fs.writeFileSync(portFile, String(this.address().port));
        }
      } catch (e) {}
      if (cb) cb();
    });
  };
}
JS;
    if (!is_file($hookFile) || @file_get_contents($hookFile) !== $hookCode) {
        @file_put_contents($hookFile, $hookCode, LOCK_EX);
    }
}

function bridge_ensure_running(
    string $appPath,
    string $nodePath,
    string $fixedPort,
    string $cwd,
    string $lockFile,
    string $pidFile,
    string $portFile,
    string $metaFile,
    string $hookFile,
    string $logFile,
    int $startupTimeout,
    bool $debugMode,
    bool $isJsFile
): int {
    $expectedFingerprint = bridge_current_fingerprint($appPath, $cwd);
    $runningMeta = is_file($metaFile) ? trim((string) @file_get_contents($metaFile)) : '';
    $needsRestart = ($runningMeta !== '' && $runningMeta !== $expectedFingerprint);

    if (!$needsRestart) {
        $port = $fixedPort !== '' ? (int) $fixedPort : (int) trim((string) @file_get_contents($portFile));
        if ($port > 0 && bridge_is_port_open($port)) {
            return $port;
        }
    }

    $lockFp = @fopen($lockFile, 'c+');
    if ($lockFp === false) {
        bridge_render_error(
            $debugMode,
            500,
            'BRIDGE',
            'Unable to open lock file',
            'Ensure PHP has write access to the temporary directory.',
            ['lockFile' => $lockFile],
            $logFile
        );
    }

    flock($lockFp, LOCK_EX);

    // Re-check inside lock (another request may have started the app)
    $runningMeta = is_file($metaFile) ? trim((string) @file_get_contents($metaFile)) : '';
    $needsRestart = ($runningMeta !== '' && $runningMeta !== $expectedFingerprint);

    if (!$needsRestart) {
        $port = $fixedPort !== '' ? (int) $fixedPort : (int) trim((string) @file_get_contents($portFile));
        if ($port > 0 && bridge_is_port_open($port)) {
            flock($lockFp, LOCK_UN);
            fclose($lockFp);
            return $port;
        }
    }

    // Stop previous process if still alive
    $oldPid = (int) trim((string) @file_get_contents($pidFile));
    if ($oldPid > 0) {
        bridge_log($logFile, 'BRIDGE', "Stopping previous process PID=$oldPid (restart=" . ($needsRestart ? 'yes' : 'no') . ')');
        bridge_kill_pid($oldPid);
    }

    @unlink($portFile);
    @unlink($pidFile);

    if ($isJsFile) {
        bridge_ensure_hook_file($hookFile);
        $execCmd = escapeshellarg($nodePath) . ' -r ' . escapeshellarg($hookFile) . ' ' . escapeshellarg($appPath);
    } else {
        if (!is_executable($appPath)) {
            flock($lockFp, LOCK_UN);
            fclose($lockFp);
            bridge_render_error(
                $debugMode,
                500,
                'BRIDGE',
                'OmniFlux binary is not executable',
                'Run chmod +x on the compiled binary or pass a .js file.',
                ['OMNIFLUX_APP' => $appPath],
                $logFile
            );
        }
        $execCmd = escapeshellarg($appPath);
    }

    $envPrefix = '';
    if ($fixedPort !== '') {
        $envPrefix .= 'PORT=' . escapeshellarg($fixedPort) . ' OMNIFLUX_FIXED_PORT=' . escapeshellarg($fixedPort) . ' ';
    } else {
        $envPrefix .= 'OMNIFLUX_PORT_FILE=' . escapeshellarg($portFile) . ' ';
    }

    $fullCmd = 'cd ' . escapeshellarg($cwd)
        . ' && ' . $envPrefix . 'nohup ' . $execCmd
        . ' >> ' . escapeshellarg($logFile) . ' 2>&1 < /dev/null & echo $!';

    bridge_log($logFile, 'BRIDGE', "Starting OmniFlux app: $execCmd (cwd=$cwd)");
    $out = [];
    @exec($fullCmd, $out, $exitCode);
    $newPid = isset($out[0]) ? (int) trim($out[0]) : 0;

    if ($newPid <= 0) {
        flock($lockFp, LOCK_UN);
        fclose($lockFp);
        bridge_render_error(
            $debugMode,
            502,
            'BRIDGE',
            'Failed to spawn OmniFlux process',
            'exec() did not return a valid PID.',
            ['command' => $execCmd, 'cwd' => $cwd],
            $logFile
        );
    }

    @file_put_contents($pidFile, (string) $newPid, LOCK_EX);
    @file_put_contents($metaFile, $expectedFingerprint, LOCK_EX);

    $deadline = microtime(true) + $startupTimeout;
    $resolvedPort = 0;

    while (microtime(true) < $deadline) {
        $candidatePort = $fixedPort !== ''
            ? (int) $fixedPort
            : (int) trim((string) @file_get_contents($portFile));

        if ($candidatePort > 0 && bridge_is_port_open($candidatePort)) {
            $resolvedPort = $candidatePort;
            break;
        }

        if (!bridge_is_pid_alive($newPid)) {
            flock($lockFp, LOCK_UN);
            fclose($lockFp);
            bridge_render_error(
                $debugMode,
                502,
                'NODE / OMNIFLUX',
                'OmniFlux process exited during startup',
                'The application terminated before opening a listening port. Check the log output below.',
                ['command' => $execCmd, 'pid' => $newPid, 'cwd' => $cwd],
                $logFile
            );
        }

        usleep(50000); // 50ms
    }

    flock($lockFp, LOCK_UN);
    fclose($lockFp);

    if ($resolvedPort <= 0) {
        bridge_render_error(
            $debugMode,
            502,
            'NODE / OMNIFLUX',
            'Timed out waiting for OmniFlux to listen',
            "Process PID=$newPid did not open a port within {$startupTimeout}s.",
            ['command' => $execCmd, 'pid' => $newPid, 'cwd' => $cwd],
            $logFile
        );
    }

    bridge_log($logFile, 'BRIDGE', "OmniFlux ready on 127.0.0.1:$resolvedPort (PID=$newPid)");
    return $resolvedPort;
}

// -----------------------------------------------------------------------------
// 5. Proxy HTTP Request to OmniFlux
// -----------------------------------------------------------------------------

$port = bridge_ensure_running(
    $appPath,
    $nodePath,
    $fixedPort,
    $cwd,
    $lockFile,
    $pidFile,
    $portFile,
    $metaFile,
    $hookFile,
    $logFile,
    $startupTimeout,
    $debugMode,
    $isJsFile
);

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$requestUri = $_SERVER['REQUEST_URI'] ?? '/';
$targetUrl = 'http://127.0.0.1:' . $port . $requestUri;

$ch = curl_init($targetUrl);
curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
curl_setopt($ch, CURLOPT_TIMEOUT, $requestTimeout);
curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);

// Forward request headers
$forwardHeaders = [];
$incomingHeaders = function_exists('getallheaders') ? getallheaders() : [];
if (empty($incomingHeaders)) {
    foreach ($_SERVER as $key => $value) {
        if (str_starts_with($key, 'HTTP_')) {
            $headerName = str_replace(' ', '-', ucwords(strtolower(str_replace('_', ' ', substr($key, 5)))));
            $incomingHeaders[$headerName] = $value;
        }
    }
}

$skipHeaders = ['connection', 'keep-alive', 'transfer-encoding', 'upgrade'];
$hasContentType = false;
foreach ($incomingHeaders as $name => $value) {
    $lower = strtolower((string) $name);
    if (in_array($lower, $skipHeaders, true)) {
        continue;
    }
    if ($lower === 'content-type') {
        $hasContentType = true;
    }
    // Skip Content-Length when rebuilding multipart payloads
    if ($lower === 'content-length' && !empty($_FILES)) {
        continue;
    }
    $forwardHeaders[] = $name . ': ' . $value;
}

if (!$hasContentType && !empty($_SERVER['CONTENT_TYPE']) && empty($_FILES)) {
    $forwardHeaders[] = 'Content-Type: ' . $_SERVER['CONTENT_TYPE'];
}

if (!empty($_SERVER['REMOTE_ADDR'])) {
    $existingXff = $incomingHeaders['X-Forwarded-For'] ?? $incomingHeaders['x-forwarded-for'] ?? '';
    $xff = $existingXff !== '' ? $existingXff . ', ' . $_SERVER['REMOTE_ADDR'] : $_SERVER['REMOTE_ADDR'];
    $forwardHeaders[] = 'X-Forwarded-For: ' . $xff;
}
$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['SERVER_PORT'] ?? '') === '443');
$forwardHeaders[] = 'X-Forwarded-Proto: ' . ($isHttps ? 'https' : 'http');

// Forward request body
if (!in_array($method, ['GET', 'HEAD'], true)) {
    if (!empty($_FILES)) {
        $postFields = $_POST;
        foreach ($_FILES as $field => $fileInfo) {
            if (is_array($fileInfo['tmp_name'])) {
                foreach ($fileInfo['tmp_name'] as $idx => $tmpName) {
                    if ($tmpName !== '' && is_uploaded_file($tmpName)) {
                        $postFields[$field . "[$idx]"] = new CURLFile(
                            $tmpName,
                            $fileInfo['type'][$idx] ?? 'application/octet-stream',
                            $fileInfo['name'][$idx] ?? 'upload'
                        );
                    }
                }
            } elseif ($fileInfo['tmp_name'] !== '' && is_uploaded_file($fileInfo['tmp_name'])) {
                $postFields[$field] = new CURLFile(
                    $fileInfo['tmp_name'],
                    $fileInfo['type'] ?? 'application/octet-stream',
                    $fileInfo['name'] ?? 'upload'
                );
            }
        }
        // Let cURL set the multipart boundary Content-Type
        $forwardHeaders = array_values(array_filter(
            $forwardHeaders,
            static fn(string $h): bool => !str_starts_with(strtolower($h), 'content-type:')
        ));
        curl_setopt($ch, CURLOPT_POSTFIELDS, $postFields);
    } else {
        $rawBody = file_get_contents('php://input');
        if ($rawBody !== false && $rawBody !== '') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $rawBody);
        }
    }
}

curl_setopt($ch, CURLOPT_HTTPHEADER, $forwardHeaders);

// Capture response headers including multiple Set-Cookie headers
$responseHeaders = [];
curl_setopt($ch, CURLOPT_HEADERFUNCTION, static function ($curl, string $headerLine) use (&$responseHeaders): int {
    $len = strlen($headerLine);
    $trimmed = trim($headerLine);
    if ($trimmed !== '' && str_contains($trimmed, ':')) {
        $responseHeaders[] = $trimmed;
    }
    return $len;
});

$responseBody = curl_exec($ch);
if ($responseBody === false) {
    $curlErr = curl_error($ch);
    $curlErrno = curl_errno($ch);
    curl_close($ch);
    bridge_render_error(
        $debugMode,
        502,
        'PROXY',
        'Failed to proxy request to OmniFlux',
        "cURL error ($curlErrno): $curlErr",
        ['targetUrl' => $targetUrl, 'port' => $port],
        $logFile
    );
}

$httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

http_response_code($httpCode > 0 ? $httpCode : 200);
$hopByHop = ['transfer-encoding', 'connection', 'keep-alive'];
foreach ($responseHeaders as $hdr) {
    [$hName] = explode(':', $hdr, 2);
    if (in_array(strtolower(trim($hName)), $hopByHop, true)) {
        continue;
    }
    header($hdr, false);
}

echo $responseBody;
