<?php
/**
 * GitHub webhook receiver — push edildiğinde sunucuda `git pull` çalıştırır.
 * Hard-defensive variant: her adımda log + try/catch, fatal'ları yakalar.
 */
declare(strict_types=1);

@ini_set('display_errors', '0');
@ini_set('log_errors', '1');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

$logFile = __DIR__ . '/deploy.log';
function deployLog(string $msg): void
{
    @file_put_contents(__DIR__ . '/deploy.log', '[' . date('c') . '] ' . $msg . PHP_EOL, FILE_APPEND);
}

// Catch fatals via shutdown handler
register_shutdown_function(function () {
    $err = error_get_last();
    if ($err && in_array($err['type'], [E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_PARSE], true)) {
        deployLog('FATAL caught: ' . $err['message'] . ' @ ' . $err['file'] . ':' . $err['line']);
        if (!headers_sent()) {
            http_response_code(500);
            // Detay yalnızca deploy.log'a; yetkisiz istemciye sunucu yolu/hata metni sızdırma.
            echo json_encode(['ok' => false, 'error' => 'fatal']);
        }
    }
});

set_error_handler(function ($severity, $message, $file, $line) {
    deployLog("ERROR [$severity]: $message @ $file:$line");
    return false; // let PHP continue default handling
});

deployLog('=== invoked, method=' . ($_SERVER['REQUEST_METHOD'] ?? '?') . ' from=' . ($_SERVER['REMOTE_ADDR'] ?? '?') . ' ===');

try {
    // 1. Load config
    $localCfg = is_file(__DIR__ . '/app/config.local.php') ? @include __DIR__ . '/app/config.local.php' : [];
    deployLog('config loaded, is_array=' . (is_array($localCfg) ? 'yes' : 'no'));
    $secret = is_array($localCfg) ? (string) ($localCfg['deploy_secret'] ?? '') : '';
    if ($secret === '') {
        deployLog('no deploy_secret configured');
        http_response_code(503);
        echo json_encode(['ok' => false, 'error' => 'deploy_secret tanimli degil.']);
        exit;
    }
    deployLog('secret len=' . strlen($secret));

    // 2. Method check
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode(['ok' => false, 'error' => 'Only POST.']);
        exit;
    }

    // 3. Signature check
    $payload = (string) file_get_contents('php://input');
    $signature = (string) ($_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? '');
    $expected = 'sha256=' . hash_hmac('sha256', $payload, $secret);
    deployLog('payload bytes=' . strlen($payload) . ' sig_present=' . ($signature !== '' ? 'yes' : 'no'));
    if (!hash_equals($expected, $signature)) {
        deployLog('signature MISMATCH');
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'Invalid signature.']);
        exit;
    }
    deployLog('signature OK');

    // 4. Event type: skip non-push events (ping etc.) gracefully
    $event = (string) ($_SERVER['HTTP_X_GITHUB_EVENT'] ?? '');
    deployLog("github_event=$event");
    if ($event === 'ping') {
        echo json_encode(['ok' => true, 'pong' => true, 'msg' => 'Webhook reachable.']);
        exit;
    }
    if ($event !== '' && $event !== 'push') {
        echo json_encode(['ok' => true, 'skipped' => true, 'event' => $event]);
        exit;
    }

    // 5. Only main branch
    $data = json_decode($payload, true);
    $ref = is_array($data) ? (string) ($data['ref'] ?? '') : '';
    deployLog("ref=$ref");
    if ($ref !== '' && $ref !== 'refs/heads/main') {
        echo json_encode(['ok' => true, 'skipped' => true, 'ref' => $ref]);
        exit;
    }

    // 6. Pre-flight: required functions
    foreach (['exec', 'escapeshellarg', 'function_exists'] as $fn) {
        if (!function_exists($fn)) {
            deployLog("MISSING function: $fn");
            http_response_code(500);
            echo json_encode(['ok' => false, 'error' => "Function disabled: $fn"]);
            exit;
        }
    }
    deployLog('required functions OK');

    // 7. Locate git binary
    $gitBin = null;
    foreach (['/usr/local/cpanel/3rdparty/bin/git', '/usr/bin/git', '/usr/local/bin/git'] as $candidate) {
        if (@is_executable($candidate)) {
            $gitBin = $candidate;
            break;
        }
    }
    if (!$gitBin) {
        $gitBin = 'git';
    }
    deployLog("gitBin=$gitBin");

    // 8. Run git pull
    $repoDir = __DIR__;
    $cmd = $gitBin . ' -C ' . escapeshellarg($repoDir) . ' pull origin main 2>&1';
    deployLog("cmd=$cmd");

    $output = [];
    $ret = -1;
    exec($cmd, $output, $ret);
    deployLog("exit=$ret\noutput:\n" . implode("\n", $output));

    if ($ret !== 0) {
        http_response_code(500);
        // Komut çıktısı yalnız deploy.log'da kalır; HTTP yanıtı sunucu yolu/remote bilgisi sızdırmaz.
        echo json_encode(['ok' => false, 'error' => 'deploy failed']);
        exit;
    }

    echo json_encode([
        'ok' => true,
        'time' => date('c'),
    ]);
} catch (Throwable $e) {
    deployLog('EXCEPTION: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    if (!headers_sent()) {
        http_response_code(500);
        // Hata detayı deploy.log'da; imza doğrulanmadan gelen isteklere iç detay verme.
        echo json_encode(['ok' => false, 'error' => 'internal error']);
    }
}
