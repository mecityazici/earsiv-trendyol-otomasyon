<?php
require __DIR__ . '/app/bootstrap.php';

// Finansal veriler ve ayar formları tarayıcı/proxy önbelleğine yazılmasın.
// Bunlar PHP seviyesinde tanımlıdır; Apache dışındaki sunucularda da uygulanır.
if (!headers_sent()) {
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('Expires: 0');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: same-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
}

$page = $_GET['page'] ?? '';
if (!$page && isset($_GET['action']) && $_GET['action'] === 'list_documents') {
    $page = 'list_documents';
}
if (!$page) {
    $page = 'automation_dashboard';
}
$action = $_POST['action'] ?? $_GET['action'] ?? null;

// Auth gate: redirects to setup_admin (no admin yet) or login (admin exists but session missing)
require_once __DIR__ . '/app/auth.php';
$pdoForAuth = getTrendyolPdo($dbConfig, $dbLastError);
if (!$pdoForAuth) {
    // Kimlik doğrulama durumu belirlenemiyorsa uygulamayı açık bırakma. Bağlantı
    // detayları kullanıcıya gösterilmez; sunucu loglarında mevcut DB teşhisi kalır.
    http_response_code(503);
    header('Content-Type: text/html; charset=UTF-8');
    header('Retry-After: 60');
    echo '<!DOCTYPE html><html lang="tr"><head><meta charset="UTF-8"><title>Hizmet Geçici Olarak Kullanılamıyor</title></head>';
    echo '<body style="font-family:sans-serif;max-width:520px;margin:80px auto;padding:20px;border:1px solid #ddd;border-radius:8px;">';
    echo '<h2>Hizmet geçici olarak kullanılamıyor</h2>';
    echo '<p>Sistem bağlantısı şu anda kurulamadı. Lütfen kısa bir süre sonra tekrar deneyin.</p>';
    echo '</body></html>';
    exit;
}
authGate($pdoForAuth, $page, $action, (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

// CSRF gateway: tüm POST request'lerde csrf_token zorunlu (login + setup_admin
// kendi içlerinde de check yapıyor, defense-in-depth). GET istekler dokunulmaz.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!authCsrfCheck($_POST['csrf_token'] ?? null)) {
        http_response_code(403);
        header('Content-Type: text/html; charset=UTF-8');
        echo '<!DOCTYPE html><html><head><title>403 Forbidden</title></head><body style="font-family:sans-serif;max-width:520px;margin:80px auto;padding:20px;border:1px solid #f99;background:#fff5f5;border-radius:8px;">';
        echo '<h2 style="color:#a00;">⚠️ Geçersiz oturum (CSRF)</h2>';
        echo '<p>İsteğin geçerli bir CSRF token taşımıyor. Bu genelde:</p>';
        echo '<ul><li>Sayfayı çok eski bir sekmeden gönderdin</li>';
        echo '<li>Oturum süresi doldu</li>';
        echo '<li>Veya tarayıcın token cookie\'sini engelledi</li></ul>';
        echo '<p><a href="/" style="display:inline-block;padding:10px 20px;background:#06c;color:#fff;text-decoration:none;border-radius:4px;">Ana Sayfaya Dön</a></p>';
        echo '</body></html>';
        exit;
    }
}

require __DIR__ . '/app/actions.php';
require __DIR__ . '/views/layout.php';
