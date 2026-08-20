<?php
declare(strict_types=1);

/**
 * Basit admin auth: tek-tenant, session-based, bcrypt hash.
 *
 * Sayfa korumasi:
 *   bootstrap.php sonunda authGate() cagrilir. Login degilse veya
 *   admin user yoksa otomatik yonlendirme yapilir.
 *
 * Ilk kullanim:
 *   admin_users bos -> /index.php?page=setup_admin sayfasi acilir
 *   Kullanici username + password belirler -> hash'lenip kaydedilir -> login'e gider.
 */

function authEnsureSchema(PDO $pdo): void
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS admin_users (
        id INT PRIMARY KEY AUTO_INCREMENT,
        username VARCHAR(64) NOT NULL UNIQUE,
        password_hash VARCHAR(255) NOT NULL,
        failed_attempts INT NOT NULL DEFAULT 0,
        locked_until TIMESTAMP NULL DEFAULT NULL,
        created_at TIMESTAMP NULL DEFAULT NULL,
        last_login_at TIMESTAMP NULL DEFAULT NULL,
        last_login_ip VARCHAR(64) NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    // Migration için ALTER (var ise hata yakalanır)
    try { $pdo->exec('ALTER TABLE admin_users ADD COLUMN failed_attempts INT NOT NULL DEFAULT 0'); } catch (PDOException) {}
    try { $pdo->exec('ALTER TABLE admin_users ADD COLUMN locked_until TIMESTAMP NULL DEFAULT NULL'); } catch (PDOException) {}
}

/**
 * HTML helper: <input type="hidden" name="csrf_token" value="...">
 * Form'larda kullanılır.
 */
function csrfField(): string
{
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(authCsrfToken(), ENT_QUOTES, 'UTF-8') . '">';
}

function authHasAnyUser(PDO $pdo): bool
{
    authEnsureSchema($pdo);
    $row = $pdo->query('SELECT COUNT(*) AS c FROM admin_users')->fetch(PDO::FETCH_ASSOC);
    return ((int) ($row['c'] ?? 0)) > 0;
}

function authCreateUser(PDO $pdo, string $username, string $plainPassword, ?string &$error = null): bool
{
    authEnsureSchema($pdo);
    $username = trim($username);
    if (strlen($username) < 3 || strlen($username) > 64) {
        $error = 'Kullanıcı adı 3-64 karakter olmalı.';
        return false;
    }
    if (strlen($plainPassword) < 8) {
        $error = 'Parola en az 8 karakter olmalı.';
        return false;
    }
    try {
        $hash = password_hash($plainPassword, PASSWORD_BCRYPT, ['cost' => 12]);
        $stmt = $pdo->prepare('INSERT INTO admin_users (username, password_hash, created_at) VALUES (:u, :h, :c)');
        return $stmt->execute([
            ':u' => $username,
            ':h' => $hash,
            ':c' => date('Y-m-d H:i:s'),
        ]);
    } catch (PDOException $e) {
        $error = $e->getCode() === '23000' ? 'Bu kullanıcı adı zaten mevcut.' : $e->getMessage();
        return false;
    }
}

/**
 * Brute-force korumalı login.
 * 5 başarısız denemeden sonra hesap 15 dakika kilitli kalır.
 * Kilit süresinin sonunda counter sıfırlanır.
 */
function authAttemptLogin(PDO $pdo, string $username, string $plainPassword, ?string &$lockReason = null): bool
{
    authEnsureSchema($pdo);
    $stmt = $pdo->prepare('SELECT id, username, password_hash, failed_attempts, locked_until FROM admin_users WHERE username = :u LIMIT 1');
    $stmt->execute([':u' => trim($username)]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    // Kilit süresi kontrolü
    if ($user && !empty($user['locked_until'])) {
        $lockedUntil = strtotime((string) $user['locked_until']);
        if ($lockedUntil && $lockedUntil > time()) {
            $remaining = (int) ceil(($lockedUntil - time()) / 60);
            $lockReason = "Hesap geçici olarak kilitli. Kalan süre: ~{$remaining} dakika.";
            return false;
        }
        // Kilit süresi dolmuş: sayacı sıfırla ki tek yanlış deneme (5 -> 6) hesabı
        // anında yeniden kilitlemesin. Önceki kod counter'ı hiç sıfırlamıyordu.
        $pdo->prepare('UPDATE admin_users SET failed_attempts = 0, locked_until = NULL WHERE id = :id')
            ->execute([':id' => $user['id']]);
        $user['failed_attempts'] = 0;
    }

    if (!$user || !password_verify($plainPassword, (string) $user['password_hash'])) {
        // Fail counter artır + 5 attempt sonrası 15 dk kilit
        if ($user) {
            $newCount = ((int) ($user['failed_attempts'] ?? 0)) + 1;
            if ($newCount >= 5) {
                $until = (new DateTimeImmutable('+15 minutes'))->format('Y-m-d H:i:s');
                $pdo->prepare('UPDATE admin_users SET failed_attempts = :c, locked_until = :u WHERE id = :id')
                    ->execute([':c' => $newCount, ':u' => $until, ':id' => $user['id']]);
                $lockReason = 'Çok fazla başarısız deneme. Hesap 15 dakika kilitlendi.';
            } else {
                $pdo->prepare('UPDATE admin_users SET failed_attempts = :c WHERE id = :id')
                    ->execute([':c' => $newCount, ':id' => $user['id']]);
            }
        }
        return false;
    }

    // Başarılı login: counter sıfırla, lock kaldır, session oluştur
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    session_regenerate_id(true);
    $_SESSION['auth_user_id'] = (int) $user['id'];
    $_SESSION['auth_username'] = (string) $user['username'];
    $_SESSION['auth_logged_in_at'] = time();

    $pdo->prepare('UPDATE admin_users SET last_login_at = :t, last_login_ip = :ip, failed_attempts = 0, locked_until = NULL WHERE id = :id')
        ->execute([
            ':t' => date('Y-m-d H:i:s'),
            ':ip' => substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 64),
            ':id' => $user['id'],
        ]);
    return true;
}

function authLogout(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    unset($_SESSION['auth_user_id'], $_SESSION['auth_username'], $_SESSION['auth_logged_in_at']);
    session_regenerate_id(true);
}

function authIsAuthenticated(): bool
{
    return !empty($_SESSION['auth_user_id']);
}

function authCurrentUsername(): ?string
{
    return $_SESSION['auth_username'] ?? null;
}

/**
 * CSRF token: lazy-init per session. Returns the token, generating if missing.
 */
function authCsrfToken(): string
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function authCsrfCheck(?string $token): bool
{
    if (!$token || empty($_SESSION['csrf_token'])) {
        return false;
    }
    return hash_equals((string) $_SESSION['csrf_token'], $token);
}

/**
 * Saf yetkilendirme kararı. DB veya header bağımlılığı olmadığı için güvenlik
 * matrisinin regresyon testlerinde doğrudan kullanılabilir.
 *
 * Public sayfa ile public action birbirinden bağımsız allowlist değildir:
 * yalnız ilgili sayfanın GET'i ve o sayfaya ait POST action çifti açıktır.
 * Böylece `protected_page + do_login` ve `login + protected_action` gibi
 * karışık istekler authentication kontrolünü atlayamaz.
 *
 * @return 'allow'|'redirect_home'|'redirect_login'|'redirect_setup'
 */
function authGateDecision(
    bool $authenticated,
    bool $needsSetup,
    string $page,
    ?string $action,
    string $requestMethod
): string {
    $method = strtoupper($requestMethod);
    $hasNoAction = $action === null || $action === '';

    if ($authenticated) {
        // Giriş yapan kullanıcı login/setup ekranlarına geri dönmez.
        return in_array($page, ['login', 'setup_admin'], true)
            ? 'redirect_home'
            : 'allow';
    }

    if ($needsSetup) {
        $isSetupPageRequest = $page === 'setup_admin'
            && $method === 'GET'
            && $hasNoAction;
        $isSetupSubmit = $page === 'setup_admin'
            && $method === 'POST'
            && $action === 'do_setup_admin';

        return ($isSetupPageRequest || $isSetupSubmit) ? 'allow' : 'redirect_setup';
    }

    $isLoginPageRequest = $page === 'login'
        && $method === 'GET'
        && $hasNoAction;
    $isLoginSubmit = $page === 'login'
        && $method === 'POST'
        && $action === 'do_login';

    return ($isLoginPageRequest || $isLoginSubmit) ? 'allow' : 'redirect_login';
}

/**
 * Page-level gate. Called from index.php.
 * Redirects unauthenticated users to setup_admin (if no admin yet) or login (otherwise).
 */
function authGate(PDO $pdo, string $page, ?string $action, ?string $requestMethod = null): void
{
    $authenticated = authIsAuthenticated();
    // Authenticated requests do not need a schema/query merely to pass the gate.
    $needsSetup = $authenticated ? false : !authHasAnyUser($pdo);
    $decision = authGateDecision(
        $authenticated,
        $needsSetup,
        $page,
        $action,
        $requestMethod ?? (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')
    );

    $location = match ($decision) {
        'redirect_home' => 'index.php',
        'redirect_login' => 'index.php?page=login',
        'redirect_setup' => 'index.php?page=setup_admin',
        default => null,
    };

    if ($location !== null) {
        header('Location: ' . $location);
        exit;
    }
}
