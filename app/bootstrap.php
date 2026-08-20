<?php
declare(strict_types=1);

// Display'i her şeyden önce kapat — sonraki uyarılar/log'lar header() çağrılarını bozmasın.
@ini_set('display_errors', '0');
@ini_set('log_errors', '1');

// Production-safe error mode. config.local.php'de 'debug' => true ile development moda geçilir.
$debugMode = false;
if (is_file(__DIR__ . '/config.local.php')) {
    $tmpLocal = @include __DIR__ . '/config.local.php';
    if (is_array($tmpLocal) && !empty($tmpLocal['debug'])) {
        $debugMode = true;
    }
}
if ($debugMode) {
    error_reporting(E_ALL);
    @ini_set('display_errors', '1');
} else {
    // E_STRICT PHP 8.4'te kaldırıldı, kullanmıyoruz.
    error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED & ~E_NOTICE);
}

require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/crypto.php';
require_once __DIR__ . '/trendyol_rate_limit.php';

use GuzzleHttp\Client;
use Mlevent\Fatura\Enums\DocumentType;
use Mlevent\Fatura\Gib;

$message = '';
$messageType = '';
$documents = [];
$documentsTotal = 0;
$documentsPage = 1;
$documentsPerPage = 50;
$trendyolOrders = [];
$result = null;
$resultTitle = '';
$resultFormat = 'json';
$dbLastError = null;
if (session_status() !== PHP_SESSION_ACTIVE) {
    // Güvenli session cookie flags (HTTPS arkasında zorunlu, JS'den okunmaz, CSRF lax)
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
            || (($_SERVER['SERVER_PORT'] ?? '') == 443);
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

$dbConfig = [
    'driver' => 'mysql',
    'host' => 'localhost',
    'port' => 3306,
    'database' => 'trendyol_panel',
    'username' => 'root',
    'password' => '',
];

// Local override: app/config.local.php (gitignore'da). Sunucu-spesifik DB credentials burada.
// Şablon: app/config.local.php.example
if (is_file(__DIR__ . '/config.local.php')) {
    $local = require __DIR__ . '/config.local.php';
    if (is_array($local) && !empty($local['db']) && is_array($local['db'])) {
        $dbConfig = array_merge($dbConfig, $local['db']);
    }
}

$config = [
    'mode' => 'test', // 'test' veya 'prod'
    'username' => '',
    'password' => '',
    'trendyol' => [
        'baseUrl' => 'https://apigw.trendyol.com',
        'sellerId' => '',
        'apiKey' => '',
        'apiSecret' => '',
        'userAgent' => '',
    ],
];

function getTrendyolPdo(array $dbConfig, ?string &$error = null): ?PDO
{
    // Süreç içi bağlantı önbelleği: her helper çağrısında yeni bağlantı + tüm
    // CREATE TABLE DDL'ini tekrar çalıştırmak hem yavaş hem max_connections riski.
    // Uzun koşularda bağlantı kopmuş olabilir (MySQL gone away) — ping ile doğrula.
    static $cache = [];
    $key = implode('|', [
        (string) ($dbConfig['host'] ?? ''),
        (string) ($dbConfig['port'] ?? ''),
        (string) ($dbConfig['database'] ?? ''),
        (string) ($dbConfig['username'] ?? ''),
    ]);
    if (isset($cache[$key])) {
        try {
            $cache[$key]->query('SELECT 1');
            return $cache[$key];
        } catch (PDOException) {
            unset($cache[$key]); // kopmuş bağlantı — aşağıda yeniden kur
        }
    }
    try {
        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            $dbConfig['host'],
            $dbConfig['port'],
            $dbConfig['database']
        );
        $pdo = new PDO($dsn, $dbConfig['username'], $dbConfig['password']);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        // Bağlantıyı utf8mb4'e zorla — DB charset latin1 olsa bile string'ler UTF-8 olarak gidip gelir.
        $pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci");
        $pdo->exec('CREATE TABLE IF NOT EXISTS trendyol_config (
            id TINYINT PRIMARY KEY,
            base_url VARCHAR(255),
            seller_id VARCHAR(255),
            api_key VARCHAR(255),
            api_secret VARCHAR(255),
            user_agent VARCHAR(255),
            updated_at TIMESTAMP NULL DEFAULT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        $pdo->exec('CREATE TABLE IF NOT EXISTS trendyol_packages (
            shipment_package_id BIGINT PRIMARY KEY,
            order_number VARCHAR(64),
            status VARCHAR(32),
            package_total_price DECIMAL(12,2) NULL,
            order_date BIGINT NULL,
            last_modified_date BIGINT NULL,
            customer_name VARCHAR(255),
            raw_json LONGTEXT,
            updated_at TIMESTAMP NULL DEFAULT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        $pdo->exec('CREATE TABLE IF NOT EXISTS trendyol_package_lines (
            line_id BIGINT PRIMARY KEY,
            shipment_package_id BIGINT,
            product_name VARCHAR(255),
            quantity DECIMAL(12,2) NULL,
            line_unit_price DECIMAL(12,2) NULL,
            vat_rate DECIMAL(6,2) NULL,
            merchant_sku VARCHAR(128),
            barcode VARCHAR(128),
            raw_json LONGTEXT,
            updated_at TIMESTAMP NULL DEFAULT NULL,
            INDEX idx_shipment_package_id (shipment_package_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        $pdo->exec('CREATE TABLE IF NOT EXISTS trendyol_invoice_uploads (
            shipment_package_id BIGINT PRIMARY KEY,
            uploaded_at TIMESTAMP NULL DEFAULT NULL,
            base_url VARCHAR(255) NULL,
            filename VARCHAR(255) NULL,
            response_json LONGTEXT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        $pdo->exec('CREATE TABLE IF NOT EXISTS gib_config (
            id TINYINT PRIMARY KEY,
            mode VARCHAR(16),
            username VARCHAR(255),
            password VARCHAR(255),
            updated_at TIMESTAMP NULL DEFAULT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        $pdo->exec('CREATE TABLE IF NOT EXISTS gib_trendyol_invoice_queue (
            uuid VARCHAR(64) PRIMARY KEY,
            shipment_package_id BIGINT NULL,
            order_number VARCHAR(64) NULL,
            line_count INT NULL,
            created_at TIMESTAMP NULL DEFAULT NULL,
            downloaded_at TIMESTAMP NULL DEFAULT NULL,
            pdf_path VARCHAR(1024) NULL,
            signed TINYINT(1) NOT NULL DEFAULT 0,
            archived TINYINT(1) NOT NULL DEFAULT 0,
            last_error TEXT NULL,
            INDEX idx_pkg_id (shipment_package_id),
            INDEX idx_downloaded (downloaded_at),
            INDEX idx_signed (signed)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        $pdo->exec('CREATE TABLE IF NOT EXISTS trendyol_api_rate_limits (
            bucket_key CHAR(64) PRIMARY KEY,
            seller_id VARCHAR(255) NOT NULL,
            base_host VARCHAR(255) NOT NULL,
            service_group VARCHAR(64) NOT NULL,
            next_allowed_at_ms BIGINT NOT NULL DEFAULT 0,
            blocked_until_ms BIGINT NOT NULL DEFAULT 0,
            consecutive_429 SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            updated_at DATETIME(6) NOT NULL,
            INDEX idx_trendyol_rate_seller (seller_id, service_group)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        $pdo->exec('CREATE TABLE IF NOT EXISTS gib_trendyol_invoice_claims (
            shipment_package_id BIGINT PRIMARY KEY,
            claim_token VARCHAR(64) NOT NULL,
            status VARCHAR(24) NOT NULL,
            uuid VARCHAR(64) NULL,
            claimed_at DATETIME NOT NULL,
            expires_at DATETIME NULL,
            updated_at DATETIME NOT NULL,
            last_error TEXT NULL,
            INDEX idx_claim_status (status),
            INDEX idx_claim_expires (expires_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        $pdo->exec('CREATE TABLE IF NOT EXISTS gib_manual_invoice_claims (
            request_token VARCHAR(64) PRIMARY KEY,
            account_key CHAR(64) NOT NULL,
            payload_hash CHAR(64) NOT NULL,
            status VARCHAR(24) NOT NULL,
            uuid VARCHAR(64) NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            last_error TEXT NULL,
            INDEX idx_manual_account_status (account_key, status),
            INDEX idx_manual_uuid (uuid)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        // Check schema metadata before DDL. Repeating a deliberately failing
        // ALTER on every PHP request causes avoidable MySQL metadata locks.
        $indexCheck = $pdo->query("SELECT 1 FROM information_schema.statistics
            WHERE table_schema = DATABASE()
              AND table_name = 'gib_trendyol_invoice_queue'
              AND index_name = 'uniq_shipment_package_id' LIMIT 1");
        if (!$indexCheck || !$indexCheck->fetchColumn()) {
            // Legacy duplicate rows cannot be repaired automatically without an
            // operator decision. Durable package claims still block new creates;
            // skip the unsafe ALTER instead of locking/failing every request.
            $duplicatePackage = $pdo->query("SELECT 1 FROM gib_trendyol_invoice_queue
                WHERE shipment_package_id IS NOT NULL
                GROUP BY shipment_package_id HAVING COUNT(*) > 1 LIMIT 1");
            if (!$duplicatePackage || !$duplicatePackage->fetchColumn()) {
                try {
                    $pdo->exec('ALTER TABLE gib_trendyol_invoice_queue ADD UNIQUE KEY uniq_shipment_package_id (shipment_package_id)');
                } catch (PDOException $e) {
                    $verifyIndex = $pdo->query("SELECT 1 FROM information_schema.statistics
                        WHERE table_schema = DATABASE()
                          AND table_name = 'gib_trendyol_invoice_queue'
                          AND index_name = 'uniq_shipment_package_id' LIMIT 1");
                    if (!$verifyIndex || !$verifyIndex->fetchColumn()) throw $e;
                }
            }
        }

        $columnCheck = $pdo->query("SELECT 1 FROM information_schema.columns
            WHERE table_schema = DATABASE()
              AND table_name = 'gib_trendyol_invoice_queue'
              AND column_name = 'archived' LIMIT 1");
        if (!$columnCheck || !$columnCheck->fetchColumn()) {
            try {
                $pdo->exec('ALTER TABLE gib_trendyol_invoice_queue ADD COLUMN archived TINYINT(1) NOT NULL DEFAULT 0');
            } catch (PDOException $e) {
                $verifyColumn = $pdo->query("SELECT 1 FROM information_schema.columns
                    WHERE table_schema = DATABASE()
                      AND table_name = 'gib_trendyol_invoice_queue'
                      AND column_name = 'archived' LIMIT 1");
                if (!$verifyColumn || !$verifyColumn->fetchColumn()) throw $e;
            }
        }
        $cache[$key] = $pdo;
        return $pdo;
    } catch (Exception $e) {
        $error = $e->getMessage();
        return null;
    }
}

function loadTrendyolConfig(array $dbConfig, ?string &$error = null): array
{
    $pdo = getTrendyolPdo($dbConfig, $error);
    if (!$pdo) {
        return [];
    }
    try {
        $stmt = $pdo->query('SELECT base_url, seller_id, api_key, api_secret, user_agent FROM trendyol_config WHERE id = 1');
        $row = $stmt ? $stmt->fetch(PDO::FETCH_ASSOC) : null;
    } catch (PDOException $e) {
        $error = $e->getMessage();
        // ÖNEMLİ: Geçici bir DB hatasında (deadlock, lock timeout, 'gone away') tabloyu
        // ASLA drop etme — bu kayıtlı API kimlik bilgilerini kalıcı olarak silerdi (eski hata).
        // getTrendyolPdo bağlantı kurulurken CREATE TABLE IF NOT EXISTS zaten çalıştırdığından
        // tablo bu noktada mevcuttur; hata geçicidir. Boş dizi dönüp hatayı çağırana bildir,
        // config değerlerini KORU. (Kalıcı şema bozulması bir sonraki taze bağlantıda düzelir.)
        return [];
    }
    if (!$row) {
        return [];
    }
    return [
        'baseUrl' => $row['base_url'] ?? '',
        'sellerId' => $row['seller_id'] ?? '',
        'apiKey' => $row['api_key'] ?? '',
        'apiSecret' => appDecryptSecretValue($row['api_secret'] ?? ''),
        'userAgent' => $row['user_agent'] ?? '',
    ];
}

function saveTrendyolConfig(array $dbConfig, array $data, ?string &$error = null): bool
{
    $pdo = getTrendyolPdo($dbConfig, $error);
    if (!$pdo) {
        return false;
    }
    try {
        $stmt = $pdo->prepare('INSERT INTO trendyol_config (id, base_url, seller_id, api_key, api_secret, user_agent, updated_at)
            VALUES (1, :base_url, :seller_id, :api_key, :api_secret, :user_agent, :updated_at)
            ON DUPLICATE KEY UPDATE
                base_url = VALUES(base_url),
                seller_id = VALUES(seller_id),
                api_key = VALUES(api_key),
                api_secret = VALUES(api_secret),
                user_agent = VALUES(user_agent),
                updated_at = VALUES(updated_at)');
        return $stmt->execute([
            ':base_url' => (string) ($data['baseUrl'] ?? ''),
            ':seller_id' => (string) ($data['sellerId'] ?? ''),
            ':api_key' => (string) ($data['apiKey'] ?? ''),
            ':api_secret' => appEncryptSecretValue((string) ($data['apiSecret'] ?? '')),
            ':user_agent' => (string) ($data['userAgent'] ?? ''),
            ':updated_at' => (new DateTimeImmutable())->format('Y-m-d H:i:s'),
        ]);
    } catch (PDOException $e) {
        $error = $e->getMessage();
        return false;
    }
}

function loadGibConfig(array $dbConfig, ?string &$error = null): array
{
    $pdo = getTrendyolPdo($dbConfig, $error);
    if (!$pdo) {
        return [];
    }
    try {
        $stmt = $pdo->query('SELECT mode, username, password FROM gib_config WHERE id = 1');
        $row = $stmt ? $stmt->fetch(PDO::FETCH_ASSOC) : null;
    } catch (PDOException $e) {
        $error = $e->getMessage();
        // Geçici DB hatasında DROP TABLE yok — kayıtlı GİB kullanıcı/parola korunur (eski hata).
        // Şema getTrendyolPdo'da bağlantı anında garanti ediliyor; boş dizi dönüp değerleri koru.
        return [];
    }
    if (!$row) {
        return [];
    }
    return [
        'mode' => (string) ($row['mode'] ?? ''),
        'username' => (string) ($row['username'] ?? ''),
        'password' => appDecryptSecretValue($row['password'] ?? ''),
    ];
}

function saveGibConfig(array $dbConfig, array $data, ?string &$error = null): bool
{
    $pdo = getTrendyolPdo($dbConfig, $error);
    if (!$pdo) {
        return false;
    }
    try {
        $stmt = $pdo->prepare('INSERT INTO gib_config (id, mode, username, password, updated_at)
            VALUES (1, :mode, :username, :password, :updated_at)
            ON DUPLICATE KEY UPDATE
                mode = VALUES(mode),
                username = VALUES(username),
                password = VALUES(password),
                updated_at = VALUES(updated_at)');
        return $stmt->execute([
            ':mode' => (string) ($data['mode'] ?? ''),
            ':username' => (string) ($data['username'] ?? ''),
            ':password' => appEncryptSecretValue((string) ($data['password'] ?? '')),
            ':updated_at' => (new DateTimeImmutable())->format('Y-m-d H:i:s'),
        ]);
    } catch (PDOException $e) {
        $error = $e->getMessage();
        return false;
    }
}

function upsertGibTrendyolInvoiceQueue(array $dbConfig, array $row, ?string &$error = null): bool
{
    $pdo = getTrendyolPdo($dbConfig, $error);
    if (!$pdo) return false;
    try {
        $stmt = $pdo->prepare('INSERT INTO gib_trendyol_invoice_queue
            (uuid, shipment_package_id, order_number, line_count, created_at, downloaded_at, pdf_path, signed, last_error)
            VALUES (:uuid, :shipment_package_id, :order_number, :line_count, :created_at, :downloaded_at, :pdf_path, :signed, :last_error)
            ON DUPLICATE KEY UPDATE
                shipment_package_id = VALUES(shipment_package_id),
                order_number = VALUES(order_number),
                line_count = VALUES(line_count),
                created_at = COALESCE(VALUES(created_at), created_at),
                downloaded_at = VALUES(downloaded_at),
                pdf_path = VALUES(pdf_path),
                signed = VALUES(signed),
                last_error = VALUES(last_error)');
        return $stmt->execute([
            ':uuid' => (string) ($row['uuid'] ?? ''),
            ':shipment_package_id' => $row['shipment_package_id'] !== null ? (int) $row['shipment_package_id'] : null,
            ':order_number' => (string) ($row['order_number'] ?? ''),
            ':line_count' => $row['line_count'] !== null ? (int) $row['line_count'] : null,
            ':created_at' => (string) ($row['created_at'] ?? ''),
            ':downloaded_at' => $row['downloaded_at'] ?? null,
            ':pdf_path' => $row['pdf_path'] ?? null,
            ':signed' => (int) ($row['signed'] ?? 0),
            ':last_error' => $row['last_error'] ?? null,
        ]);
    } catch (PDOException $e) {
        $error = $e->getMessage();
        return false;
    }
}

function gibManualInvoiceAccountKey(array $config, ?Gib $gib = null): string
{
    $username = trim((string) ($config['username'] ?? ''));
    if ($gib instanceof Gib) {
        $credentials = $gib->getCredentials();
        $effectiveUsername = trim((string) ($credentials['username'] ?? ''));
        if ($effectiveUsername !== '') $username = $effectiveUsername;
    }
    return hash('sha256', strtolower(trim((string) ($config['mode'] ?? 'test')))
        . '|' . $username);
}

/** @return array{status: 'completed', uuid: string}|null */
function findCompletedGibManualInvoiceClaim(
    array $dbConfig,
    string $accountKey,
    string $requestToken,
    string $payloadHash,
    ?string &$error = null
): ?array {
    $error = null;
    $accountKey = strtolower(trim($accountKey));
    $requestToken = strtolower(trim($requestToken));
    $payloadHash = strtolower(trim($payloadHash));
    if (preg_match('/^[a-f0-9]{64}$/', $accountKey) !== 1
        || preg_match('/^[a-f0-9]{48}$/', $requestToken) !== 1
        || preg_match('/^[a-f0-9]{64}$/', $payloadHash) !== 1) {
        $error = 'Gecersiz manuel fatura claim anahtari.';
        return null;
    }

    $pdo = getTrendyolPdo($dbConfig, $error);
    if (!$pdo) return null;
    try {
        $stmt = $pdo->prepare('SELECT account_key, payload_hash, status, uuid
            FROM gib_manual_invoice_claims WHERE request_token = :token LIMIT 1');
        $stmt->execute([':token' => $requestToken]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            $error = 'Tamamlanmis manuel fatura icin kalici DB kaniti bulunamadi.';
            return null;
        }
        if (!hash_equals((string) ($row['account_key'] ?? ''), $accountKey)) {
            $error = 'Tamamlanmis manuel fatura anahtari farkli bir GIB hesabina ait.';
            return null;
        }
        if (!hash_equals((string) ($row['payload_hash'] ?? ''), $payloadHash)) {
            $error = 'Tamamlanmis manuel fatura anahtari farkli icerikle kullanilamaz.';
            return null;
        }
        $uuid = trim((string) ($row['uuid'] ?? ''));
        if ((string) ($row['status'] ?? '') !== 'completed' || $uuid === '') {
            $error = 'Kalici manuel fatura kaniti tamamlanmis durumda degil.';
            return null;
        }
        return ['status' => 'completed', 'uuid' => $uuid];
    } catch (PDOException $e) {
        $error = $e->getMessage();
        return null;
    }
}

/**
 * Account-wide durable barrier for plain/manual invoice creation.
 *
 * @return array{status: 'claimed'|'completed', uuid: string}|null
 */
function beginGibManualInvoiceClaim(
    array $dbConfig,
    string $accountKey,
    string $requestToken,
    string $payloadHash,
    ?string &$error = null
): ?array {
    $error = null;
    $accountKey = strtolower(trim($accountKey));
    $requestToken = strtolower(trim($requestToken));
    $payloadHash = strtolower(trim($payloadHash));
    if (preg_match('/^[a-f0-9]{64}$/', $accountKey) !== 1
        || preg_match('/^[a-f0-9]{48}$/', $requestToken) !== 1
        || preg_match('/^[a-f0-9]{64}$/', $payloadHash) !== 1) {
        $error = 'Gecersiz manuel fatura claim anahtari.';
        return null;
    }

    $pdo = getTrendyolPdo($dbConfig, $error);
    if (!$pdo) return null;
    $lockName = 'fatura_manual_' . substr($accountKey, 0, 40);
    $lockHeld = false;
    try {
        $lockStmt = $pdo->prepare('SELECT GET_LOCK(:name, 10)');
        $lockStmt->execute([':name' => $lockName]);
        $lockHeld = (int) $lockStmt->fetchColumn() === 1;
        if (!$lockHeld) {
            $error = 'Baska bir manuel fatura islemi claim aliyor; GIB istegi gonderilmedi.';
            return null;
        }

        $pdo->beginTransaction();
        $same = $pdo->prepare('SELECT account_key, payload_hash, status, uuid, updated_at
            FROM gib_manual_invoice_claims WHERE request_token = :token LIMIT 1 FOR UPDATE');
        $same->execute([':token' => $requestToken]);
        $existing = $same->fetch(PDO::FETCH_ASSOC);
        if (is_array($existing)) {
            if (!hash_equals((string) ($existing['account_key'] ?? ''), $accountKey)) {
                $pdo->rollBack();
                $error = 'Manuel fatura anahtari farkli bir GIB hesabina ait.';
                return null;
            }
            if (!hash_equals((string) ($existing['payload_hash'] ?? ''), $payloadHash)) {
                $pdo->rollBack();
                $error = 'Tamamlanmis/ayrilmis manuel fatura anahtari farkli icerikle kullanilamaz.';
                return null;
            }
            $status = (string) ($existing['status'] ?? 'unknown');
            $uuid = trim((string) ($existing['uuid'] ?? ''));
            $updatedAt = strtotime((string) ($existing['updated_at'] ?? '')) ?: 0;
            if ($status === 'processing' && $updatedAt < (time() - 600)) {
                $expire = $pdo->prepare("UPDATE gib_manual_invoice_claims
                    SET status = 'uncertain', updated_at = :updated_at,
                        last_error = COALESCE(last_error, 'Manuel claim suresi doldu; GIB portali uzlastirilmali.')
                    WHERE request_token = :token AND account_key = :account_key AND status = 'processing'");
                $expire->execute([
                    ':updated_at' => (new DateTimeImmutable())->format('Y-m-d H:i:s'),
                    ':token' => $requestToken,
                    ':account_key' => $accountKey,
                ]);
                $status = 'uncertain';
            }
            $pdo->commit();
            if ($status === 'completed' && $uuid !== '') {
                return ['status' => 'completed', 'uuid' => $uuid];
            }
            $error = 'Bu manuel fatura istegi halen kilitli (durum: ' . $status
                . ', uzlastirma anahtari: ' . $requestToken . ').';
            return null;
        }

        $active = $pdo->prepare("SELECT request_token, status, updated_at
            FROM gib_manual_invoice_claims
            WHERE account_key = :account_key AND status IN ('processing', 'uncertain')
            ORDER BY updated_at DESC LIMIT 1 FOR UPDATE");
        $active->execute([':account_key' => $accountKey]);
        $activeRow = $active->fetch(PDO::FETCH_ASSOC);
        if (is_array($activeRow)) {
            $activeToken = (string) ($activeRow['request_token'] ?? '');
            $activeStatus = (string) ($activeRow['status'] ?? 'unknown');
            $updatedAt = strtotime((string) ($activeRow['updated_at'] ?? '')) ?: 0;
            if ($activeStatus === 'processing' && $updatedAt < (time() - 600)) {
                $expire = $pdo->prepare("UPDATE gib_manual_invoice_claims
                    SET status = 'uncertain', updated_at = :updated_at,
                        last_error = COALESCE(last_error, 'Manuel claim suresi doldu; GIB portali uzlastirilmali.')
                    WHERE request_token = :token AND status = 'processing'");
                $expire->execute([
                    ':updated_at' => (new DateTimeImmutable())->format('Y-m-d H:i:s'),
                    ':token' => $activeToken,
                ]);
                $activeStatus = 'uncertain';
            }
            $pdo->commit();
            $error = 'Hesapta sonucu kesinlesmemis manuel fatura islemi var (durum: '
                . $activeStatus . ', uzlastirma anahtari: ' . $activeToken
                . '); yeni GIB istegi gonderilmedi.';
            return null;
        }

        $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');
        $insert = $pdo->prepare('INSERT INTO gib_manual_invoice_claims
            (request_token, account_key, payload_hash, status, uuid, created_at, updated_at, last_error)
            VALUES (:token, :account_key, :payload_hash, :status, NULL, :created_at, :updated_at, NULL)');
        $insert->execute([
            ':token' => $requestToken,
            ':account_key' => $accountKey,
            ':payload_hash' => $payloadHash,
            ':status' => 'processing',
            ':created_at' => $now,
            ':updated_at' => $now,
        ]);
        $pdo->commit();
        return ['status' => 'claimed', 'uuid' => ''];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = $e->getMessage();
        return null;
    } finally {
        if ($lockHeld) {
            try {
                $pdo->prepare('SELECT RELEASE_LOCK(:name)')->execute([':name' => $lockName]);
            } catch (Throwable) {
            }
        }
    }
}

function completeGibManualInvoiceClaim(
    array $dbConfig,
    string $accountKey,
    string $requestToken,
    string $uuid,
    ?string &$error = null
): bool {
    return updateGibManualInvoiceClaim(
        $dbConfig,
        $accountKey,
        $requestToken,
        'completed',
        $uuid,
        null,
        $error
    );
}

function markGibManualInvoiceClaimUncertain(
    array $dbConfig,
    string $accountKey,
    string $requestToken,
    ?string $uuid,
    string $message,
    ?string &$error = null
): bool {
    return updateGibManualInvoiceClaim(
        $dbConfig,
        $accountKey,
        $requestToken,
        'uncertain',
        $uuid,
        $message,
        $error
    );
}

function updateGibManualInvoiceClaim(
    array $dbConfig,
    string $accountKey,
    string $requestToken,
    string $status,
    ?string $uuid,
    ?string $lastError,
    ?string &$error = null
): bool {
    $error = null;
    if (!in_array($status, ['completed', 'uncertain'], true)) {
        $error = 'Gecersiz manuel claim durumu.';
        return false;
    }
    $accountKey = strtolower(trim($accountKey));
    $requestToken = strtolower(trim($requestToken));
    $uuid = ($uuid !== null && trim($uuid) !== '') ? trim($uuid) : null;
    if (preg_match('/^[a-f0-9]{64}$/', $accountKey) !== 1
        || preg_match('/^[a-f0-9]{48}$/', $requestToken) !== 1) {
        $error = 'Gecersiz manuel fatura claim anahtari.';
        return false;
    }
    $pdo = getTrendyolPdo($dbConfig, $error);
    if (!$pdo) return false;
    try {
        $pdo->beginTransaction();
        $currentQuery = $pdo->prepare('SELECT status, uuid FROM gib_manual_invoice_claims
            WHERE request_token = :token AND account_key = :account_key LIMIT 1 FOR UPDATE');
        $currentQuery->execute([
            ':token' => $requestToken,
            ':account_key' => $accountKey,
        ]);
        $current = $currentQuery->fetch(PDO::FETCH_ASSOC);
        if (!is_array($current)) {
            $pdo->rollBack();
            $error = 'Manuel fatura claim sahibi dogrulanamadi.';
            return false;
        }
        $currentStatus = (string) ($current['status'] ?? 'unknown');
        $currentUuid = trim((string) ($current['uuid'] ?? ''));

        if ($status === 'completed' && $currentStatus === 'completed') {
            if ($uuid !== null && $currentUuid !== '' && hash_equals(strtolower($currentUuid), strtolower($uuid))) {
                $pdo->commit();
                return true;
            }
            $pdo->rollBack();
            $error = 'Tamamlanmis manuel claim UUID degeri uyusmuyor.';
            return false;
        }
        if (!in_array($currentStatus, ['processing', 'uncertain'], true)) {
            $pdo->rollBack();
            $error = 'Manuel fatura claim durumu guncellemeye uygun degil: ' . $currentStatus;
            return false;
        }
        if ($uuid !== null && $currentUuid !== ''
            && !hash_equals(strtolower($currentUuid), strtolower($uuid))) {
            $pdo->rollBack();
            $error = 'Manuel fatura claim UUID sahipligi degisti.';
            return false;
        }

        $stmt = $pdo->prepare('UPDATE gib_manual_invoice_claims
            SET status = :status, uuid = COALESCE(:uuid, uuid), updated_at = :updated_at, last_error = :last_error
            WHERE request_token = :token AND account_key = :account_key AND status = :from_status');
        $stmt->execute([
            ':status' => $status,
            ':uuid' => $uuid,
            ':updated_at' => (new DateTimeImmutable())->format('Y-m-d H:i:s'),
            ':last_error' => $lastError,
            ':token' => $requestToken,
            ':account_key' => $accountKey,
            ':from_status' => $currentStatus,
        ]);
        if ($stmt->rowCount() > 1) {
            $pdo->rollBack();
            $error = 'Manuel fatura claim sahibi/durumu dogrulanamadi.';
            return false;
        }
        $pdo->commit();
        return true;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = $e->getMessage();
        return false;
    }
}

function releaseGibManualInvoiceClaim(
    array $dbConfig,
    string $accountKey,
    string $requestToken,
    ?string &$error = null
): bool {
    $error = null;
    $pdo = getTrendyolPdo($dbConfig, $error);
    if (!$pdo) return false;
    try {
        $stmt = $pdo->prepare("DELETE FROM gib_manual_invoice_claims
            WHERE request_token = :token AND account_key = :account_key AND status = 'processing'");
        $stmt->execute([
            ':token' => strtolower(trim($requestToken)),
            ':account_key' => strtolower(trim($accountKey)),
        ]);
        if ($stmt->rowCount() !== 1) {
            $error = 'Manuel fatura claim guvenle serbest birakilamadi.';
            return false;
        }
        return true;
    } catch (PDOException $e) {
        $error = $e->getMessage();
        return false;
    }
}

/**
 * Atomically reserve a Trendyol package before the external GIB mutation.
 *
 * A timed-out "creating" claim is converted to "uncertain", never silently
 * stolen: after a process crash the portal may already contain the draft.
 * Callers may release only an operation proven to have stopped before the
 * external mutation (DraftPreflightException) and owned by their token.
 */
function beginGibTrendyolInvoiceClaim(
    array $dbConfig,
    int $shipmentPackageId,
    ?string &$error = null,
    int $ttlSeconds = 600
): ?string {
    $error = null;
    if ($shipmentPackageId <= 0) {
        $error = 'Gecersiz shipmentPackageId.';
        return null;
    }
    $pdo = getTrendyolPdo($dbConfig, $error);
    if (!$pdo) {
        return null;
    }

    $token = bin2hex(random_bytes(16));
    $now = new DateTimeImmutable('now', new DateTimeZone('Europe/Istanbul'));
    $expires = $now->modify('+' . max(60, min(3600, $ttlSeconds)) . ' seconds');

    try {
        $pdo->beginTransaction();

        // Existing durable queue data always wins over a new claim.
        $queue = $pdo->prepare('SELECT uuid FROM gib_trendyol_invoice_queue WHERE shipment_package_id = ? LIMIT 1 FOR UPDATE');
        $queue->execute([$shipmentPackageId]);
        $queuedUuid = trim((string) ($queue->fetchColumn() ?: ''));
        if ($queuedUuid !== '') {
            $pdo->rollBack();
            $error = 'Bu paket icin zaten kuyruk kaydi var (UUID: ' . $queuedUuid . ').';
            return null;
        }

        $claimQuery = $pdo->prepare('SELECT claim_token, status, uuid, expires_at, last_error
            FROM gib_trendyol_invoice_claims WHERE shipment_package_id = ? LIMIT 1 FOR UPDATE');
        $claimQuery->execute([$shipmentPackageId]);
        $existingClaim = $claimQuery->fetch(PDO::FETCH_ASSOC);
        if (is_array($existingClaim)) {
            $status = (string) ($existingClaim['status'] ?? 'unknown');
            $uuid = trim((string) ($existingClaim['uuid'] ?? ''));
            $expiresAt = trim((string) ($existingClaim['expires_at'] ?? ''));

            // A crashed owner cannot prove that it failed before the external
            // effect. Expiry changes the diagnosis but remains fail-closed.
            if ($status === 'creating' && $uuid === '' && $expiresAt !== ''
                && $expiresAt < $now->format('Y-m-d H:i:s')) {
                $expire = $pdo->prepare("UPDATE gib_trendyol_invoice_claims
                    SET status = 'uncertain', expires_at = NULL, updated_at = :updated,
                        last_error = COALESCE(last_error, 'Claim suresi doldu; GIB taslagi manuel uzlastirilmali.')
                    WHERE shipment_package_id = :package_id AND claim_token = :claim_token");
                $expire->execute([
                    ':updated' => $now->format('Y-m-d H:i:s'),
                    ':package_id' => $shipmentPackageId,
                    ':claim_token' => (string) ($existingClaim['claim_token'] ?? ''),
                ]);
                $status = 'uncertain';
            }

            $pdo->commit();
            $error = 'Bu paket baska bir GIB olusturma islemi tarafindan ayrilmis'
                . ' (durum: ' . $status . ($uuid !== '' ? ', UUID: ' . $uuid : '') . ').';
            return null;
        }

        $insert = $pdo->prepare('INSERT INTO gib_trendyol_invoice_claims
            (shipment_package_id, claim_token, status, uuid, claimed_at, expires_at, updated_at, last_error)
            VALUES (:package_id, :token, :status, NULL, :claimed_at, :expires_at, :updated_at, NULL)');
        $insert->execute([
            ':package_id' => $shipmentPackageId,
            ':token' => $token,
            ':status' => 'creating',
            ':claimed_at' => $now->format('Y-m-d H:i:s'),
            ':expires_at' => $expires->format('Y-m-d H:i:s'),
            ':updated_at' => $now->format('Y-m-d H:i:s'),
        ]);
        $pdo->commit();
        return $token;
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        try {
            $stmt = $pdo->prepare('SELECT status, uuid, expires_at, last_error
                FROM gib_trendyol_invoice_claims WHERE shipment_package_id = ? LIMIT 1');
            $stmt->execute([$shipmentPackageId]);
            $claim = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable) {
            $claim = null;
        }
        if (is_array($claim)) {
            $uuid = trim((string) ($claim['uuid'] ?? ''));
            $status = (string) ($claim['status'] ?? 'unknown');
            $error = 'Bu paket baska bir GIB olusturma islemi tarafindan ayrilmis'
                . ' (durum: ' . $status . ($uuid !== '' ? ', UUID: ' . $uuid : '') . ').';
        } else {
            $error = $e->getMessage();
        }
        return null;
    }
}

function getGibTrendyolInvoiceClaimByPackageId(
    array $dbConfig,
    int $shipmentPackageId,
    ?string &$error = null
): ?array {
    $error = null;
    $pdo = getTrendyolPdo($dbConfig, $error);
    if (!$pdo) return null;
    try {
        $stmt = $pdo->prepare('SELECT shipment_package_id, claim_token, status, uuid,
                claimed_at, expires_at, updated_at, last_error
            FROM gib_trendyol_invoice_claims WHERE shipment_package_id = ? LIMIT 1');
        $stmt->execute([$shipmentPackageId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    } catch (PDOException $e) {
        $error = $e->getMessage();
        return null;
    }
}

function completeGibTrendyolInvoiceClaim(
    array $dbConfig,
    int $shipmentPackageId,
    string $claimToken,
    string $uuid,
    ?string &$error = null
): bool {
    return updateGibTrendyolInvoiceClaimOwned(
        $dbConfig, $shipmentPackageId, $claimToken, 'completed', $uuid, null, $error
    );
}

function markGibTrendyolInvoiceClaimUncertain(
    array $dbConfig,
    int $shipmentPackageId,
    string $claimToken,
    ?string $uuid,
    string $message,
    ?string &$error = null
): bool {
    return updateGibTrendyolInvoiceClaimOwned(
        $dbConfig, $shipmentPackageId, $claimToken, 'uncertain', $uuid, $message, $error
    );
}

function updateGibTrendyolInvoiceClaimOwned(
    array $dbConfig,
    int $shipmentPackageId,
    string $claimToken,
    string $status,
    ?string $uuid,
    ?string $lastError,
    ?string &$error = null
): bool {
    $error = null;
    if (!in_array($status, ['completed', 'uncertain'], true) || $claimToken === '') {
        $error = 'Gecersiz claim guncellemesi.';
        return false;
    }
    $pdo = getTrendyolPdo($dbConfig, $error);
    if (!$pdo) return false;
    try {
        $stmt = $pdo->prepare('UPDATE gib_trendyol_invoice_claims
            SET status = :status, uuid = COALESCE(:uuid, uuid), expires_at = NULL,
                updated_at = :updated_at, last_error = :last_error
            WHERE shipment_package_id = :package_id AND claim_token = :claim_token');
        $stmt->execute([
            ':status' => $status,
            ':uuid' => ($uuid !== null && $uuid !== '') ? $uuid : null,
            ':updated_at' => (new DateTimeImmutable())->format('Y-m-d H:i:s'),
            ':last_error' => $lastError,
            ':package_id' => $shipmentPackageId,
            ':claim_token' => $claimToken,
        ]);
        if ($stmt->rowCount() !== 1) {
            $error = 'Claim sahibi/durumu dogrulanamadi.';
            return false;
        }
        return true;
    } catch (PDOException $e) {
        $error = $e->getMessage();
        return false;
    }
}

/** Release only a definitely failed, still-creating claim owned by this caller. */
function releaseGibTrendyolInvoiceClaim(
    array $dbConfig,
    int $shipmentPackageId,
    string $claimToken,
    ?string &$error = null
): bool {
    $error = null;
    $pdo = getTrendyolPdo($dbConfig, $error);
    if (!$pdo) return false;
    try {
        $stmt = $pdo->prepare("DELETE FROM gib_trendyol_invoice_claims
            WHERE shipment_package_id = :package_id AND claim_token = :claim_token
              AND status = 'creating' AND uuid IS NULL");
        $stmt->execute([
            ':package_id' => $shipmentPackageId,
            ':claim_token' => $claimToken,
        ]);
        if ($stmt->rowCount() !== 1) {
            $error = 'Claim serbest birakilamadi; sahiplik veya durum degismis.';
            return false;
        }
        return true;
    } catch (PDOException $e) {
        $error = $e->getMessage();
        return false;
    }
}

function listGibTrendyolUncertainClaims(
    array $dbConfig,
    int $limit = 50,
    ?string &$error = null
): array {
    $error = null;
    $pdo = getTrendyolPdo($dbConfig, $error);
    if (!$pdo) return [];
    $limit = max(1, min(200, $limit));
    $baseWhere = "WHERE c.status = 'uncertain' AND (c.uuid IS NULL OR c.uuid = '')
            ORDER BY c.updated_at DESC LIMIT {$limit}";
    try {
        $sql = "SELECT c.shipment_package_id, c.claimed_at, c.updated_at, c.last_error,
                o.trendyol_order_number, o.total_amount, o.customer_name, o.state AS automation_state,
                o.error_message AS automation_error, p.order_number AS cache_order_number,
                p.package_total_price, p.customer_name AS cache_customer_name
            FROM gib_trendyol_invoice_claims c
            LEFT JOIN automation_orders o ON o.shipment_package_id = c.shipment_package_id
            LEFT JOIN trendyol_packages p ON p.shipment_package_id = c.shipment_package_id
            {$baseWhere}";
        $stmt = $pdo->query($sql);
        return $stmt ? ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: []) : [];
    } catch (PDOException) {
        try {
            $stmt = $pdo->query("SELECT c.shipment_package_id, c.claimed_at, c.updated_at, c.last_error
                FROM gib_trendyol_invoice_claims c {$baseWhere}");
            return $stmt ? ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: []) : [];
        } catch (PDOException $e) {
            $error = $e->getMessage();
            return [];
        }
    }
}

/**
 * Atomically adopt a read-only verified GIB draft for a UUID-less uncertain
 * Trendyol package claim. The caller must verify the remote draft first and
 * keep the automation named lock for the whole transaction.
 */
function reconcileGibTrendyolInvoiceClaimWithPdo(
    PDO $pdo,
    int $shipmentPackageId,
    string $claimToken,
    string $uuid,
    string $orderNumber,
    int $lineCount,
    bool $signed,
    ?string &$error = null
): bool {
    $error = null;
    $claimToken = strtolower(trim($claimToken));
    $uuid = strtolower(trim($uuid));
    $orderNumber = trim($orderNumber);
    if ($shipmentPackageId <= 0
        || preg_match('/^[a-f0-9]{32}$/', $claimToken) !== 1
        || !\Ramsey\Uuid\Uuid::isValid($uuid)
        || $orderNumber === ''
        || $lineCount <= 0) {
        $error = 'Gecersiz GIB uzlastirma girdisi.';
        return false;
    }
    if ($pdo->inTransaction()) {
        $error = 'GIB uzlastirmasi mevcut bir transaction icinde baslatilamaz.';
        return false;
    }

    $forUpdate = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
        ? ' FOR UPDATE'
        : '';
    try {
        $pdo->beginTransaction();

        $claimStmt = $pdo->prepare('SELECT claim_token, status, uuid, claimed_at
            FROM gib_trendyol_invoice_claims WHERE shipment_package_id = ?' . $forUpdate);
        $claimStmt->execute([$shipmentPackageId]);
        $claim = $claimStmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($claim)) {
            throw new RuntimeException('Uzlastirilacak paket claim kaydi bulunamadi.');
        }

        $claimStatus = (string) ($claim['status'] ?? '');
        $claimUuid = strtolower(trim((string) ($claim['uuid'] ?? '')));
        if ($claimStatus === 'completed' && hash_equals($uuid, $claimUuid)) {
            $queueCheck = $pdo->prepare('SELECT uuid FROM gib_trendyol_invoice_queue
                WHERE shipment_package_id = ?' . $forUpdate);
            $queueCheck->execute([$shipmentPackageId]);
            $queueUuid = strtolower(trim((string) ($queueCheck->fetchColumn() ?: '')));
            if ($queueUuid !== '' && hash_equals($uuid, $queueUuid)) {
                $pdo->commit();
                return true;
            }
            throw new RuntimeException('Tamamlanmis claim icin ayni UUID kuyruk kaniti bulunamadi.');
        }
        if ($claimStatus !== 'uncertain' || $claimUuid !== '') {
            throw new RuntimeException('Paket claim durumu UUID baglamaya uygun degil.');
        }
        if (!hash_equals(strtolower((string) ($claim['claim_token'] ?? '')), $claimToken)) {
            throw new RuntimeException('Paket claim sahipligi uzlastirma sirasinda degisti.');
        }

        $queueStmt = $pdo->prepare('SELECT uuid, shipment_package_id FROM gib_trendyol_invoice_queue
            WHERE shipment_package_id = ? OR LOWER(uuid) = ?' . $forUpdate);
        $queueStmt->execute([$shipmentPackageId, $uuid]);
        if ($queueStmt->fetch(PDO::FETCH_ASSOC)) {
            throw new RuntimeException('Paket veya UUID baska bir kuyruk kaydina ait.');
        }

        $otherClaimStmt = $pdo->prepare('SELECT shipment_package_id FROM gib_trendyol_invoice_claims
            WHERE LOWER(COALESCE(uuid, \'\')) = ? AND shipment_package_id <> ?' . $forUpdate);
        $otherClaimStmt->execute([$uuid, $shipmentPackageId]);
        if ($otherClaimStmt->fetchColumn() !== false) {
            throw new RuntimeException('UUID baska bir paket claim kaydina ait.');
        }

        $automationStmt = $pdo->prepare('SELECT id FROM automation_orders
            WHERE shipment_package_id = ? OR LOWER(COALESCE(invoice_uuid, \'\')) = ? LIMIT 1' . $forUpdate);
        $automationStmt->execute([$shipmentPackageId, $uuid]);
        if ($automationStmt->fetchColumn() !== false) {
            throw new RuntimeException(
                'Paket otomasyon akisina ait; batch durumu uzlastirilmadan manuel UUID baglanamaz.'
            );
        }

        $now = (new DateTimeImmutable('now', new DateTimeZone('Europe/Istanbul')))->format('Y-m-d H:i:s');
        $createdAt = trim((string) ($claim['claimed_at'] ?? '')) ?: $now;
        $insert = $pdo->prepare('INSERT INTO gib_trendyol_invoice_queue
            (uuid, shipment_package_id, order_number, line_count, created_at,
             downloaded_at, pdf_path, signed, archived, last_error)
            VALUES (:uuid, :package_id, :order_number, :line_count, :created_at,
                    NULL, NULL, :signed, 0, NULL)');
        $insert->execute([
            ':uuid' => $uuid,
            ':package_id' => $shipmentPackageId,
            ':order_number' => $orderNumber,
            ':line_count' => $lineCount,
            ':created_at' => $createdAt,
            ':signed' => $signed ? 1 : 0,
        ]);

        $update = $pdo->prepare("UPDATE gib_trendyol_invoice_claims
            SET status = 'completed', uuid = :uuid, expires_at = NULL,
                updated_at = :updated_at, last_error = :last_error
            WHERE shipment_package_id = :package_id AND claim_token = :claim_token
              AND status = 'uncertain' AND (uuid IS NULL OR uuid = '')");
        $update->execute([
            ':uuid' => $uuid,
            ':updated_at' => $now,
            ':last_error' => 'Manuel GIB taslak uzlastirmasi tamamlandi.',
            ':package_id' => $shipmentPackageId,
            ':claim_token' => $claimToken,
        ]);
        if ($update->rowCount() !== 1) {
            throw new RuntimeException('Paket claim compare-and-set guncellemesi basarisiz.');
        }

        $pdo->commit();
        return true;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = $e->getMessage();
        return false;
    }
}

/**
 * Atomically bind a read-only verified GIB draft to an automation order whose
 * create result is unknown. Unlike the manual adoption helper, this also moves
 * the automation order to the next resumable state in the same transaction.
 *
 * The caller must verify the remote draft first and hold the automation named
 * lock for the entire operation.
 */
function reconcileGibTrendyolAutomationOrderWithPdo(
    PDO $pdo,
    int $orderId,
    int $shipmentPackageId,
    string $claimToken,
    string $uuid,
    string $orderNumber,
    string $recipientIdentity,
    int $lineCount,
    bool $signed,
    ?string &$error = null
): bool {
    $error = null;
    $claimToken = strtolower(trim($claimToken));
    $uuid = strtolower(trim($uuid));
    $orderNumber = trim($orderNumber);
    $recipientIdentity = preg_replace('/\s+/u', '', trim($recipientIdentity)) ?? '';
    if ($orderId <= 0
        || $shipmentPackageId <= 0
        || preg_match('/^[a-f0-9]{32}$/', $claimToken) !== 1
        || !\Ramsey\Uuid\Uuid::isValid($uuid)
        || $orderNumber === ''
        || preg_match('/^(?:[0-9]{10}|[0-9]{11})$/', $recipientIdentity) !== 1
        || $lineCount <= 0) {
        $error = 'Gecersiz otomasyon GIB uzlastirma girdisi.';
        return false;
    }
    if ($pdo->inTransaction()) {
        $error = 'Otomasyon GIB uzlastirmasi mevcut bir transaction icinde baslatilamaz.';
        return false;
    }

    $forUpdate = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
        ? ' FOR UPDATE'
        : '';
    try {
        $pdo->beginTransaction();

        $orderStmt = $pdo->prepare('SELECT id, batch_id, state, invoice_uuid,
                shipment_package_id, trendyol_order_number
            FROM automation_orders WHERE id = ?' . $forUpdate);
        $orderStmt->execute([$orderId]);
        $order = $orderStmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($order)) {
            throw new RuntimeException('Uzlastirilacak otomasyon siparisi bulunamadi.');
        }
        if ((int) ($order['shipment_package_id'] ?? 0) !== $shipmentPackageId
            || !hash_equals($orderNumber, trim((string) ($order['trendyol_order_number'] ?? '')))) {
            throw new RuntimeException('Otomasyon siparis/paket kaniti uzlastirma girdisiyle uyusmuyor.');
        }

        $claimStmt = $pdo->prepare('SELECT claim_token, status, uuid, claimed_at
            FROM gib_trendyol_invoice_claims WHERE shipment_package_id = ?' . $forUpdate);
        $claimStmt->execute([$shipmentPackageId]);
        $claim = $claimStmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($claim)) {
            throw new RuntimeException('Uzlastirilacak otomasyon paket claim kaydi bulunamadi.');
        }

        $claimStatus = (string) ($claim['status'] ?? '');
        $claimUuid = strtolower(trim((string) ($claim['uuid'] ?? '')));
        $orderUuid = strtolower(trim((string) ($order['invoice_uuid'] ?? '')));
        if ($claimStatus === 'completed' && hash_equals($uuid, $claimUuid) && hash_equals($uuid, $orderUuid)) {
            $queueCheck = $pdo->prepare('SELECT uuid, signed FROM gib_trendyol_invoice_queue
                WHERE shipment_package_id = ?' . $forUpdate);
            $queueCheck->execute([$shipmentPackageId]);
            $queue = $queueCheck->fetch(PDO::FETCH_ASSOC);
            if (!is_array($queue) || !hash_equals($uuid, strtolower(trim((string) ($queue['uuid'] ?? ''))))) {
                throw new RuntimeException('Tamamlanmis otomasyon uzlastirmasinda UUID kuyruk kaniti bulunamadi.');
            }
            if ($signed && (int) ($queue['signed'] ?? 0) !== 1) {
                $pdo->prepare('UPDATE gib_trendyol_invoice_queue SET signed = 1, last_error = NULL
                    WHERE shipment_package_id = ? AND LOWER(uuid) = ?')
                    ->execute([$shipmentPackageId, $uuid]);
                if ((string) ($order['state'] ?? '') === 'invoice_created') {
                    $pdo->prepare("UPDATE automation_orders SET state = 'sms_completed', error_message = NULL,
                            updated_at = :updated_at
                        WHERE id = :id AND state = 'invoice_created' AND LOWER(invoice_uuid) = :uuid")
                        ->execute([
                            ':updated_at' => (new DateTimeImmutable())->format('Y-m-d H:i:s'),
                            ':id' => $orderId,
                            ':uuid' => $uuid,
                        ]);
                }
            }
            $pdo->commit();
            return true;
        }

        if ((string) ($order['state'] ?? '') !== 'creation_unknown' || $orderUuid !== '') {
            throw new RuntimeException('Otomasyon siparis durumu UUID baglamaya uygun degil.');
        }
        if ($claimStatus !== 'uncertain' || $claimUuid !== '') {
            throw new RuntimeException('Otomasyon paket claim durumu UUID baglamaya uygun degil.');
        }
        if (!hash_equals(strtolower((string) ($claim['claim_token'] ?? '')), $claimToken)) {
            throw new RuntimeException('Otomasyon paket claim sahipligi uzlastirma sirasinda degisti.');
        }

        $queueStmt = $pdo->prepare('SELECT uuid, shipment_package_id FROM gib_trendyol_invoice_queue
            WHERE shipment_package_id = ? OR LOWER(uuid) = ?' . $forUpdate);
        $queueStmt->execute([$shipmentPackageId, $uuid]);
        if ($queueStmt->fetch(PDO::FETCH_ASSOC)) {
            throw new RuntimeException('Paket veya UUID baska bir kuyruk kaydina ait.');
        }

        $otherClaimStmt = $pdo->prepare('SELECT shipment_package_id FROM gib_trendyol_invoice_claims
            WHERE LOWER(COALESCE(uuid, \'\')) = ? AND shipment_package_id <> ?' . $forUpdate);
        $otherClaimStmt->execute([$uuid, $shipmentPackageId]);
        if ($otherClaimStmt->fetchColumn() !== false) {
            throw new RuntimeException('UUID baska bir paket claim kaydina ait.');
        }

        $otherOrderStmt = $pdo->prepare('SELECT id FROM automation_orders
            WHERE id <> ? AND LOWER(COALESCE(invoice_uuid, \'\')) = ? LIMIT 1' . $forUpdate);
        $otherOrderStmt->execute([$orderId, $uuid]);
        if ($otherOrderStmt->fetchColumn() !== false) {
            throw new RuntimeException('UUID baska bir otomasyon siparisine ait.');
        }

        $now = (new DateTimeImmutable('now', new DateTimeZone('Europe/Istanbul')))->format('Y-m-d H:i:s');
        $createdAt = trim((string) ($claim['claimed_at'] ?? '')) ?: $now;
        $insert = $pdo->prepare('INSERT INTO gib_trendyol_invoice_queue
            (uuid, shipment_package_id, order_number, line_count, created_at,
             downloaded_at, pdf_path, signed, archived, last_error)
            VALUES (:uuid, :package_id, :order_number, :line_count, :created_at,
                    NULL, NULL, :signed, 0, NULL)');
        $insert->execute([
            ':uuid' => $uuid,
            ':package_id' => $shipmentPackageId,
            ':order_number' => $orderNumber,
            ':line_count' => $lineCount,
            ':created_at' => $createdAt,
            ':signed' => $signed ? 1 : 0,
        ]);

        $claimUpdate = $pdo->prepare("UPDATE gib_trendyol_invoice_claims
            SET status = 'completed', uuid = :uuid, expires_at = NULL,
                updated_at = :updated_at, last_error = :last_error
            WHERE shipment_package_id = :package_id AND claim_token = :claim_token
              AND status = 'uncertain' AND (uuid IS NULL OR uuid = '')");
        $claimUpdate->execute([
            ':uuid' => $uuid,
            ':updated_at' => $now,
            ':last_error' => 'Otomasyon GIB taslak uzlastirmasi tamamlandi.',
            ':package_id' => $shipmentPackageId,
            ':claim_token' => $claimToken,
        ]);
        if ($claimUpdate->rowCount() !== 1) {
            throw new RuntimeException('Otomasyon paket claim compare-and-set guncellemesi basarisiz.');
        }

        $nextState = $signed ? 'sms_completed' : 'invoice_created';
        $orderUpdate = $pdo->prepare('UPDATE automation_orders
            SET state = :state, invoice_uuid = :uuid, customer_tckn = :recipient,
                error_message = NULL, updated_at = :updated_at
            WHERE id = :id AND shipment_package_id = :package_id
              AND state = \'creation_unknown\' AND (invoice_uuid IS NULL OR invoice_uuid = \'\')');
        $orderUpdate->execute([
            ':state' => $nextState,
            ':uuid' => $uuid,
            ':recipient' => $recipientIdentity,
            ':updated_at' => $now,
            ':id' => $orderId,
            ':package_id' => $shipmentPackageId,
        ]);
        if ($orderUpdate->rowCount() !== 1) {
            throw new RuntimeException('Otomasyon siparis UUID/state compare-and-set guncellemesi basarisiz.');
        }

        $pdo->commit();
        return true;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = $e->getMessage();
        return false;
    }
}

/**
 * Normalize UUIDs and optional operator-supplied UUID => shipmentPackageId
 * links used while reconciling a correlation-unknown draft.
 *
 * @return array{uuids: list<string>, links: array<string, int>}|null
 */
function normalizeGibTrendyolDeletionInputs(
    array $uuids,
    array $uuidPackageLinks,
    ?string &$error = null
): ?array {
    $error = null;
    $normalizedUuids = [];
    $uuidLookup = [];
    foreach ($uuids as $rawUuid) {
        $uuid = trim((string) $rawUuid);
        if ($uuid === '') continue;
        $key = strtolower($uuid);
        if (!isset($uuidLookup[$key])) {
            $uuidLookup[$key] = $uuid;
            $normalizedUuids[] = $uuid;
        }
    }
    if ($normalizedUuids === []) {
        $error = 'Temizlenecek UUID yok.';
        return null;
    }

    $normalizedLinks = [];
    $packageOwners = [];
    foreach ($uuidPackageLinks as $rawUuid => $rawPackageId) {
        $uuidKey = strtolower(trim((string) $rawUuid));
        $packageText = trim((string) $rawPackageId);
        if (!isset($uuidLookup[$uuidKey])) {
            $error = 'Paket eslemesindeki UUID silme listesinde yok: ' . (string) $rawUuid;
            return null;
        }
        if (preg_match('/^[1-9][0-9]*$/', $packageText) !== 1) {
            $error = 'Gecersiz shipmentPackageId: ' . $packageText;
            return null;
        }
        $packageId = (int) $packageText;
        if ($packageId <= 0) {
            $error = 'Gecersiz shipmentPackageId: ' . $packageText;
            return null;
        }
        $uuid = $uuidLookup[$uuidKey];
        if (isset($normalizedLinks[$uuid]) && $normalizedLinks[$uuid] !== $packageId) {
            $error = 'Ayni UUID iki farkli shipmentPackageId ile eslestirilemez: ' . $uuid;
            return null;
        }
        if (isset($packageOwners[$packageId]) && $packageOwners[$packageId] !== $uuidKey) {
            $error = "Ayni shipmentPackageId birden fazla UUID ile eslestirilemez: {$packageId}";
            return null;
        }
        $packageOwners[$packageId] = $uuidKey;
        $normalizedLinks[$uuid] = $packageId;
    }

    return ['uuids' => $normalizedUuids, 'links' => $normalizedLinks];
}

/** @return array<string, string>|null UUID => durable manual request token */
function normalizeGibManualDeletionLinks(
    array $uuids,
    array $uuidRequestLinks,
    ?string &$error = null
): ?array {
    $error = null;
    $uuidLookup = [];
    foreach ($uuids as $rawUuid) {
        $uuid = trim((string) $rawUuid);
        if ($uuid !== '') $uuidLookup[strtolower($uuid)] = $uuid;
    }
    $normalized = [];
    $tokenOwners = [];
    foreach ($uuidRequestLinks as $rawUuid => $rawToken) {
        $uuidKey = strtolower(trim((string) $rawUuid));
        $token = strtolower(trim((string) $rawToken));
        if (!isset($uuidLookup[$uuidKey])) {
            $error = 'Manuel claim eslemesindeki UUID silme listesinde yok: ' . (string) $rawUuid;
            return null;
        }
        if (preg_match('/^[a-f0-9]{48}$/', $token) !== 1) {
            $error = 'Gecersiz manuel uzlastirma anahtari: ' . $token;
            return null;
        }
        $uuid = $uuidLookup[$uuidKey];
        if (isset($normalized[$uuid]) && !hash_equals($normalized[$uuid], $token)) {
            $error = 'Ayni UUID iki manuel claim anahtariyla eslestirilemez: ' . $uuid;
            return null;
        }
        if (isset($tokenOwners[$token]) && $tokenOwners[$token] !== $uuidKey) {
            $error = 'Ayni manuel claim anahtari iki UUID ile eslestirilemez.';
            return null;
        }
        $normalized[$uuid] = $token;
        $tokenOwners[$token] = $uuidKey;
    }
    return $normalized;
}

function assertGibManualDraftDeletionSafe(
    array $dbConfig,
    array $uuids,
    array $uuidRequestLinks = [],
    string $accountKey = '',
    ?string &$error = null
): bool {
    $accountKey = strtolower(trim($accountKey));
    if (preg_match('/^[a-f0-9]{64}$/', $accountKey) !== 1) {
        $error = 'Gecersiz GIB manuel hesap anahtari; uzak taslaga dokunulmadi.';
        return false;
    }
    $normalized = normalizeGibTrendyolDeletionInputs($uuids, [], $error);
    if ($normalized === null) return false;
    $uuids = $normalized['uuids'];
    $uuidRequestLinks = normalizeGibManualDeletionLinks($uuids, $uuidRequestLinks, $error);
    if ($uuidRequestLinks === null) return false;

    $pdo = getTrendyolPdo($dbConfig, $error);
    if (!$pdo) return false;
    $uuidKeys = array_fill_keys(array_map('strtolower', $uuids), true);
    $explicitTokenByUuid = [];
    $explicitUuidByToken = [];
    foreach ($uuidRequestLinks as $uuid => $token) {
        $explicitTokenByUuid[strtolower($uuid)] = $token;
        $explicitUuidByToken[$token] = strtolower($uuid);
    }
    $tokens = array_values($uuidRequestLinks);
    $placeholders = implode(',', array_fill(0, count($uuids), '?'));
    try {
        $pdo->beginTransaction();
        $sql = "SELECT request_token, account_key, status, uuid FROM gib_manual_invoice_claims
                WHERE uuid IN ({$placeholders})";
        $params = $uuids;
        if ($tokens !== []) {
            $tokenPlaceholders = implode(',', array_fill(0, count($tokens), '?'));
            $sql .= " OR request_token IN ({$tokenPlaceholders})";
            $params = array_merge($params, $tokens);
        }
        $sql .= ' FOR UPDATE';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $foundTokens = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $token = strtolower(trim((string) ($row['request_token'] ?? '')));
            $claimAccountKey = strtolower(trim((string) ($row['account_key'] ?? '')));
            $status = (string) ($row['status'] ?? 'unknown');
            $uuid = trim((string) ($row['uuid'] ?? ''));
            if ($token !== '') $foundTokens[$token] = true;
            if (!hash_equals($claimAccountKey, $accountKey)) {
                $error = 'Manuel claim farkli bir GIB hesabina ait; silme durduruldu.';
                $pdo->rollBack();
                return false;
            }
            if ($status === 'processing') {
                $error = 'Manuel fatura createDraft islemi halen processing; GIB taslagi silinmedi.';
                $pdo->rollBack();
                return false;
            }
            if (!in_array($status, ['completed', 'uncertain'], true)) {
                $error = 'Manuel fatura claim durumu silmeye uygun degil: ' . $status;
                $pdo->rollBack();
                return false;
            }
            if ($uuid !== '' && !isset($uuidKeys[strtolower($uuid)])) {
                $error = 'Manuel claim baska bir UUID ile eslesiyor; silme durduruldu.';
                $pdo->rollBack();
                return false;
            }
            $uuidKey = strtolower($uuid);
            if ($uuid !== '' && isset($explicitTokenByUuid[$uuidKey])
                && !hash_equals($explicitTokenByUuid[$uuidKey], $token)) {
                $error = 'UUID mevcut manuel claim sahibinden farkli bir anahtarla eslestirildi.';
                $pdo->rollBack();
                return false;
            }
            if ($uuid !== '' && isset($explicitUuidByToken[$token])
                && !hash_equals($explicitUuidByToken[$token], $uuidKey)) {
                $error = 'Manuel claim anahtari baska bir UUID ile eslesiyor; silme durduruldu.';
                $pdo->rollBack();
                return false;
            }
        }
        foreach ($tokens as $token) {
            if (!isset($foundTokens[$token])) {
                $error = 'Manuel uzlastirma anahtari icin kalici claim bulunamadi: ' . $token;
                $pdo->rollBack();
                return false;
            }
        }
        $pdo->commit();
        return true;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = $e->getMessage();
        return false;
    }
}

/**
 * Fail closed before a remote GIB deletion when the UUID/package is still part
 * of an active automation or an in-flight createDraft claim.
 */
function assertGibTrendyolDraftDeletionSafe(
    array $dbConfig,
    array $uuids,
    array $uuidPackageLinks = [],
    ?string &$error = null
): bool {
    $normalized = normalizeGibTrendyolDeletionInputs($uuids, $uuidPackageLinks, $error);
    if ($normalized === null) return false;
    $uuids = $normalized['uuids'];
    $uuidPackageLinks = $normalized['links'];

    $pdo = getTrendyolPdo($dbConfig, $error);
    if (!$pdo) return false;
    $uuidPlaceholders = implode(',', array_fill(0, count($uuids), '?'));
    $uuidKeys = array_fill_keys(array_map('strtolower', $uuids), true);
    $explicitPackageByUuid = [];
    foreach ($uuidPackageLinks as $linkedUuid => $linkedPackageId) {
        $explicitPackageByUuid[strtolower($linkedUuid)] = $linkedPackageId;
    }

    try {
        $pdo->beginTransaction();

        $packageIds = array_values(array_unique(array_values($uuidPackageLinks)));
        $queueSql = "SELECT uuid, shipment_package_id FROM gib_trendyol_invoice_queue
                     WHERE uuid IN ({$uuidPlaceholders})";
        $queueParams = $uuids;
        if ($packageIds !== []) {
            $packagePlaceholders = implode(',', array_fill(0, count($packageIds), '?'));
            $queueSql .= " OR shipment_package_id IN ({$packagePlaceholders})";
            $queueParams = array_merge($queueParams, $packageIds);
        }
        $queueSql .= ' FOR UPDATE';
        $queueStmt = $pdo->prepare($queueSql);
        $queueStmt->execute($queueParams);
        $queueRows = $queueStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        foreach ($queueRows as $row) {
            $rowUuid = trim((string) ($row['uuid'] ?? ''));
            $packageId = (int) ($row['shipment_package_id'] ?? 0);
            if ($packageId <= 0) continue;
            if (!isset($uuidKeys[strtolower($rowUuid)])) {
                $error = "Paket {$packageId} baska bir kuyruk UUID'sine bagli; silme durduruldu.";
                $pdo->rollBack();
                return false;
            }
            $rowUuidKey = strtolower($rowUuid);
            if (isset($explicitPackageByUuid[$rowUuidKey])
                && $explicitPackageByUuid[$rowUuidKey] !== $packageId) {
                $error = "UUID {$rowUuid} yerelde paket {$packageId} ile eslesiyor; girilen paket "
                    . $explicitPackageByUuid[$rowUuidKey] . ' ile kanitlar acilamaz.';
                $pdo->rollBack();
                return false;
            }
            $packageIds[] = $packageId;
        }
        $packageIds = array_values(array_unique(array_filter(
            $packageIds,
            static fn (int $id): bool => $id > 0
        )));

        $claimSql = "SELECT shipment_package_id, status, uuid
                     FROM gib_trendyol_invoice_claims
                     WHERE uuid IN ({$uuidPlaceholders})";
        $claimParams = $uuids;
        if ($packageIds !== []) {
            $packagePlaceholders = implode(',', array_fill(0, count($packageIds), '?'));
            $claimSql .= " OR shipment_package_id IN ({$packagePlaceholders})";
            $claimParams = array_merge($claimParams, $packageIds);
        }
        $claimSql .= ' FOR UPDATE';
        $claimStmt = $pdo->prepare($claimSql);
        $claimStmt->execute($claimParams);
        $claimRows = $claimStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $evidencePackages = [];
        foreach ($claimRows as $row) {
            $packageId = (int) ($row['shipment_package_id'] ?? 0);
            $status = (string) ($row['status'] ?? 'unknown');
            $claimUuid = trim((string) ($row['uuid'] ?? ''));
            if ($packageId > 0) {
                $evidencePackages[$packageId] = true;
                $packageIds[] = $packageId;
            }
            if ($status === 'creating') {
                $error = "Paket {$packageId} icin GIB taslagi halen olusturuluyor; silme yapilmadi.";
                $pdo->rollBack();
                return false;
            }
            if (!in_array($status, ['completed', 'uncertain'], true)) {
                $error = "Paket {$packageId} claim durumu guvenli silmeye uygun degil: {$status}";
                $pdo->rollBack();
                return false;
            }
            if ($claimUuid !== '' && !isset($uuidKeys[strtolower($claimUuid)])) {
                $error = "Paket {$packageId} baska bir claim UUID'sine bagli; silme durduruldu.";
                $pdo->rollBack();
                return false;
            }
            $claimUuidKey = strtolower($claimUuid);
            if ($claimUuid !== '' && isset($explicitPackageByUuid[$claimUuidKey])
                && $explicitPackageByUuid[$claimUuidKey] !== $packageId) {
                $error = "UUID {$claimUuid} claim kaydinda paket {$packageId} sahibi; girilen paket eslesmiyor.";
                $pdo->rollBack();
                return false;
            }
        }
        $packageIds = array_values(array_unique(array_filter(
            $packageIds,
            static fn (int $id): bool => $id > 0
        )));

        $tableCheck = $pdo->query("SELECT 1 FROM information_schema.tables
            WHERE table_schema = DATABASE() AND table_name = 'automation_orders' LIMIT 1");
        if ($tableCheck && $tableCheck->fetchColumn()) {
            $orderSql = "SELECT id, shipment_package_id, invoice_uuid, state
                         FROM automation_orders
                         WHERE invoice_uuid IN ({$uuidPlaceholders})";
            $orderParams = $uuids;
            if ($packageIds !== []) {
                $packagePlaceholders = implode(',', array_fill(0, count($packageIds), '?'));
                $orderSql .= " OR shipment_package_id IN ({$packagePlaceholders})";
                $orderParams = array_merge($orderParams, $packageIds);
            }
            $orderSql .= ' FOR UPDATE';
            $orderStmt = $pdo->prepare($orderSql);
            $orderStmt->execute($orderParams);
            foreach ($orderStmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                $packageId = (int) ($row['shipment_package_id'] ?? 0);
                $state = (string) ($row['state'] ?? 'unknown');
                $orderUuid = trim((string) ($row['invoice_uuid'] ?? ''));
                if ($packageId > 0) {
                    $evidencePackages[$packageId] = true;
                    $packageIds[] = $packageId;
                }
                if ($orderUuid !== '' && !isset($uuidKeys[strtolower($orderUuid)])) {
                    $error = "Paket {$packageId} baska bir otomasyon UUID'sine bagli; silme durduruldu.";
                    $pdo->rollBack();
                    return false;
                }
                $orderUuidKey = strtolower($orderUuid);
                if ($orderUuid !== '' && isset($explicitPackageByUuid[$orderUuidKey])
                    && $explicitPackageByUuid[$orderUuidKey] !== $packageId) {
                    $error = "UUID {$orderUuid} otomasyon kaydinda paket {$packageId} sahibi; girilen paket eslesmiyor.";
                    $pdo->rollBack();
                    return false;
                }
                if (!in_array($state, ['failed', 'creation_unknown'], true)) {
                    $error = "Taslak aktif otomasyon akisinda (siparis #{$row['id']}, durum: {$state}); silme yapilmadi.";
                    $pdo->rollBack();
                    return false;
                }
            }
        }
        $packageIds = array_values(array_unique(array_filter(
            $packageIds,
            static fn (int $id): bool => $id > 0
        )));

        // Packages discovered through a claim/order UUID must be checked back
        // against every evidence table before the remote mutation. This closes
        // the UUID-known / queue-missing crash path and prevents a hidden active
        // claim on an order-derived package from being skipped.
        if ($packageIds !== []) {
            $packagePlaceholders = implode(',', array_fill(0, count($packageIds), '?'));
            $finalQueue = $pdo->prepare("SELECT uuid, shipment_package_id
                FROM gib_trendyol_invoice_queue
                WHERE shipment_package_id IN ({$packagePlaceholders}) FOR UPDATE");
            $finalQueue->execute($packageIds);
            foreach ($finalQueue->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                $rowUuid = trim((string) ($row['uuid'] ?? ''));
                $packageId = (int) ($row['shipment_package_id'] ?? 0);
                $rowUuidKey = strtolower($rowUuid);
                if (!isset($uuidKeys[$rowUuidKey])) {
                    $error = "Paket {$packageId} baska bir kuyruk UUID'sine bagli; silme durduruldu.";
                    $pdo->rollBack();
                    return false;
                }
                if (isset($explicitPackageByUuid[$rowUuidKey])
                    && $explicitPackageByUuid[$rowUuidKey] !== $packageId) {
                    $error = "UUID {$rowUuid} yerelde paket {$packageId} sahibi; girilen paket eslesmiyor.";
                    $pdo->rollBack();
                    return false;
                }
            }

            $finalClaims = $pdo->prepare("SELECT shipment_package_id, status, uuid
                FROM gib_trendyol_invoice_claims
                WHERE shipment_package_id IN ({$packagePlaceholders}) FOR UPDATE");
            $finalClaims->execute($packageIds);
            foreach ($finalClaims->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                $packageId = (int) ($row['shipment_package_id'] ?? 0);
                $status = (string) ($row['status'] ?? 'unknown');
                $claimUuid = trim((string) ($row['uuid'] ?? ''));
                if ($status === 'creating') {
                    $error = "Paket {$packageId} icin GIB taslagi halen olusturuluyor; silme yapilmadi.";
                    $pdo->rollBack();
                    return false;
                }
                if (!in_array($status, ['completed', 'uncertain'], true)) {
                    $error = "Paket {$packageId} claim durumu guvenli silmeye uygun degil: {$status}";
                    $pdo->rollBack();
                    return false;
                }
                if ($claimUuid !== '' && !isset($uuidKeys[strtolower($claimUuid)])) {
                    $error = "Paket {$packageId} baska bir claim UUID'sine bagli; silme durduruldu.";
                    $pdo->rollBack();
                    return false;
                }
            }
        }

        foreach ($uuidPackageLinks as $linkedPackageId) {
            if (!isset($evidencePackages[$linkedPackageId])) {
                $error = "ShipmentPackageId {$linkedPackageId} icin uzlastirilabilir yerel claim/siparis kaniti bulunamadi.";
                $pdo->rollBack();
                return false;
            }
        }

        $pdo->commit();
        return true;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = $e->getMessage();
        return false;
    }
}

/**
 * Remove local duplicate-prevention evidence only after the caller has verified
 * that GIB deleted every requested draft. The transaction intentionally leaves
 * all locks/evidence in place on any local failure. UUID-less uncertain claims
 * can be reconciled only through an explicit UUID => package/request-token link.
 */
function clearGibTrendyolInvoiceEvidenceAfterVerifiedDeletion(
    array $dbConfig,
    array $uuids,
    ?string &$error = null,
    array $uuidPackageLinks = [],
    ?int &$reconciledCount = null,
    array $manualRequestLinks = [],
    string $manualAccountKey = ''
): bool {
    $reconciledCount = 0;
    $normalized = normalizeGibTrendyolDeletionInputs($uuids, $uuidPackageLinks, $error);
    if ($normalized === null) return false;
    $uuids = $normalized['uuids'];
    $uuidPackageLinks = $normalized['links'];
    $manualRequestLinks = normalizeGibManualDeletionLinks($uuids, $manualRequestLinks, $error);
    if ($manualRequestLinks === null) return false;
    $manualAccountKey = strtolower(trim($manualAccountKey));
    if (preg_match('/^[a-f0-9]{64}$/', $manualAccountKey) !== 1) {
        $error = 'Gecersiz GIB manuel hesap anahtari; yerel kanitlar korunuyor.';
        return false;
    }
    if (!assertGibTrendyolDraftDeletionSafe($dbConfig, $uuids, $uuidPackageLinks, $error)) return false;
    if (!assertGibManualDraftDeletionSafe(
        $dbConfig,
        $uuids,
        $manualRequestLinks,
        $manualAccountKey,
        $error
    )) return false;

    $pdo = getTrendyolPdo($dbConfig, $error);
    if (!$pdo) return false;

    $placeholders = implode(',', array_fill(0, count($uuids), '?'));
    $uuidKeys = array_fill_keys(array_map('strtolower', $uuids), true);
    try {
        $pdo->beginTransaction();
        $packageQuery = $pdo->prepare(
            "SELECT uuid, shipment_package_id FROM gib_trendyol_invoice_queue
             WHERE uuid IN ({$placeholders}) AND shipment_package_id IS NOT NULL FOR UPDATE"
        );
        $packageQuery->execute($uuids);
        $queueRows = $packageQuery->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $packageIds = array_values($uuidPackageLinks);
        foreach ($queueRows as $row) {
            $packageId = (int) ($row['shipment_package_id'] ?? 0);
            if ($packageId > 0) $packageIds[] = $packageId;
        }
        $packageIds = array_values(array_unique($packageIds));

        $claimSql = "SELECT shipment_package_id, status, uuid FROM gib_trendyol_invoice_claims
                     WHERE uuid IN ({$placeholders})";
        $claimParams = $uuids;
        if ($packageIds !== []) {
            $packagePlaceholders = implode(',', array_fill(0, count($packageIds), '?'));
            $claimSql .= " OR shipment_package_id IN ({$packagePlaceholders})";
            $claimParams = array_merge($claimParams, $packageIds);
        }
        $claimSql .= ' FOR UPDATE';
        $claimQuery = $pdo->prepare($claimSql);
        $claimQuery->execute($claimParams);
        $claimRows = $claimQuery->fetchAll(PDO::FETCH_ASSOC) ?: [];
        foreach ($claimRows as $claimRow) {
            if ((string) ($claimRow['status'] ?? '') === 'creating') {
                throw new RuntimeException(
                    'Aktif creating claim degisti; yerel kanitlar korunarak uzlastirma durduruldu.'
                );
            }
            $claimPackageId = (int) ($claimRow['shipment_package_id'] ?? 0);
            if ($claimPackageId > 0) $packageIds[] = $claimPackageId;
        }
        $packageIds = array_values(array_unique($packageIds));

        $tableCheck = $pdo->query("SELECT 1 FROM information_schema.tables
            WHERE table_schema = DATABASE() AND table_name = 'automation_orders' LIMIT 1");
        $hasAutomationOrders = (bool) ($tableCheck && $tableCheck->fetchColumn());
        if ($hasAutomationOrders) {
            $orderSql = "SELECT id, shipment_package_id, invoice_uuid, state
                         FROM automation_orders WHERE invoice_uuid IN ({$placeholders})";
            $orderParams = $uuids;
            if ($packageIds !== []) {
                $packagePlaceholders = implode(',', array_fill(0, count($packageIds), '?'));
                $orderSql .= " OR shipment_package_id IN ({$packagePlaceholders})";
                $orderParams = array_merge($orderParams, $packageIds);
            }
            $orderSql .= ' FOR UPDATE';
            $orderQuery = $pdo->prepare($orderSql);
            $orderQuery->execute($orderParams);
            foreach ($orderQuery->fetchAll(PDO::FETCH_ASSOC) ?: [] as $orderRow) {
                $state = (string) ($orderRow['state'] ?? 'unknown');
                $orderUuid = trim((string) ($orderRow['invoice_uuid'] ?? ''));
                if (!in_array($state, ['failed', 'creation_unknown'], true)
                    || ($orderUuid !== '' && !isset($uuidKeys[strtolower($orderUuid)]))) {
                    throw new RuntimeException('Otomasyon kaydi silme sirasinda degisti; yerel kanitlar korundu.');
                }
                $orderPackageId = (int) ($orderRow['shipment_package_id'] ?? 0);
                if ($orderPackageId > 0) $packageIds[] = $orderPackageId;
            }
        }

        // Lock and revalidate durable plain/manual claims in the same
        // transaction that removes the verified evidence. This closes the gap
        // between preflight and local reconciliation after GIB confirmed delete.
        $manualTokens = array_values($manualRequestLinks);
        $manualSql = "SELECT request_token, account_key, status, uuid FROM gib_manual_invoice_claims
                      WHERE uuid IN ({$placeholders})";
        $manualParams = $uuids;
        if ($manualTokens !== []) {
            $manualTokenPlaceholders = implode(',', array_fill(0, count($manualTokens), '?'));
            $manualSql .= " OR request_token IN ({$manualTokenPlaceholders})";
            $manualParams = array_merge($manualParams, $manualTokens);
        }
        $manualSql .= ' FOR UPDATE';
        $manualQuery = $pdo->prepare($manualSql);
        $manualQuery->execute($manualParams);
        $manualFoundTokens = [];
        $manualExplicitUuidByToken = [];
        foreach ($manualRequestLinks as $manualUuid => $manualToken) {
            $manualExplicitUuidByToken[$manualToken] = strtolower($manualUuid);
        }
        foreach ($manualQuery->fetchAll(PDO::FETCH_ASSOC) ?: [] as $manualRow) {
            $manualToken = strtolower(trim((string) ($manualRow['request_token'] ?? '')));
            $claimAccountKey = strtolower(trim((string) ($manualRow['account_key'] ?? '')));
            $manualStatus = (string) ($manualRow['status'] ?? 'unknown');
            $manualUuid = trim((string) ($manualRow['uuid'] ?? ''));
            if ($manualToken !== '') $manualFoundTokens[$manualToken] = true;
            if (!hash_equals($claimAccountKey, $manualAccountKey)) {
                throw new RuntimeException(
                    'Manuel claim farkli bir GIB hesabina ait; yerel kanitlar korundu.'
                );
            }
            if (!in_array($manualStatus, ['completed', 'uncertain'], true)) {
                throw new RuntimeException(
                    'Manuel fatura claim durumu silme sirasinda degisti; yerel kanitlar korundu.'
                );
            }
            if ($manualUuid !== '' && !isset($uuidKeys[strtolower($manualUuid)])) {
                throw new RuntimeException('Manuel claim baska UUID ile degisti; yerel kanitlar korundu.');
            }
            if (isset($manualExplicitUuidByToken[$manualToken]) && $manualUuid !== ''
                && !hash_equals($manualExplicitUuidByToken[$manualToken], strtolower($manualUuid))) {
                throw new RuntimeException('Manuel claim UUID sahipligi silme sirasinda degisti.');
            }
        }
        foreach ($manualTokens as $manualToken) {
            if (!isset($manualFoundTokens[$manualToken])) {
                throw new RuntimeException(
                    'Manuel uzlastirma anahtari silme sirasinda kayboldu; yerel kanitlar korundu.'
                );
            }
        }
        $packageIds = array_values(array_unique($packageIds));

        // Re-lock claims/queues for every package discovered through UUID-linked
        // claim/order rows. No package-scoped evidence may point at another UUID.
        if ($packageIds !== []) {
            $packagePlaceholders = implode(',', array_fill(0, count($packageIds), '?'));
            $finalQueue = $pdo->prepare("SELECT uuid FROM gib_trendyol_invoice_queue
                WHERE shipment_package_id IN ({$packagePlaceholders}) FOR UPDATE");
            $finalQueue->execute($packageIds);
            foreach ($finalQueue->fetchAll(PDO::FETCH_COLUMN) ?: [] as $queueUuid) {
                if (!isset($uuidKeys[strtolower(trim((string) $queueUuid))])) {
                    throw new RuntimeException('Paket kuyrugu baska UUID ile degisti; yerel kanitlar korundu.');
                }
            }
            $finalClaims = $pdo->prepare("SELECT status, uuid FROM gib_trendyol_invoice_claims
                WHERE shipment_package_id IN ({$packagePlaceholders}) FOR UPDATE");
            $finalClaims->execute($packageIds);
            foreach ($finalClaims->fetchAll(PDO::FETCH_ASSOC) ?: [] as $claimRow) {
                $status = (string) ($claimRow['status'] ?? 'unknown');
                $claimUuid = trim((string) ($claimRow['uuid'] ?? ''));
                if (!in_array($status, ['completed', 'uncertain'], true)
                    || ($claimUuid !== '' && !isset($uuidKeys[strtolower($claimUuid)]))) {
                    throw new RuntimeException('Paket claim kaydi silme sirasinda degisti; yerel kanitlar korundu.');
                }
            }
        }

        $queueDelete = $pdo->prepare(
            "DELETE FROM gib_trendyol_invoice_queue WHERE uuid IN ({$placeholders})"
        );
        $queueDelete->execute($uuids);

        $claimSql = "DELETE FROM gib_trendyol_invoice_claims
                     WHERE status IN ('completed', 'uncertain')
                       AND (uuid IN ({$placeholders})";
        $claimParams = $uuids;
        if ($packageIds !== []) {
            $packagePlaceholders = implode(',', array_fill(0, count($packageIds), '?'));
            $claimSql .= " OR (shipment_package_id IN ({$packagePlaceholders})
                               AND (uuid IS NULL OR uuid IN ({$placeholders})))";
            $claimParams = array_merge($claimParams, $packageIds, $uuids);
        }
        $claimSql .= ')';
        $claimDelete = $pdo->prepare($claimSql);
        $claimDelete->execute($claimParams);

        $manualDeleteSql = "DELETE FROM gib_manual_invoice_claims
                            WHERE account_key = ?
                              AND status IN ('completed', 'uncertain')
                              AND (uuid IN ({$placeholders})";
        $manualDeleteParams = array_merge([$manualAccountKey], $uuids);
        if ($manualTokens !== []) {
            $manualTokenPlaceholders = implode(',', array_fill(0, count($manualTokens), '?'));
            $manualDeleteSql .= " OR (request_token IN ({$manualTokenPlaceholders})
                                      AND (uuid IS NULL OR uuid = '' OR uuid IN ({$placeholders})))";
            $manualDeleteParams = array_merge($manualDeleteParams, $manualTokens, $uuids);
        }
        $manualDeleteSql .= ')';
        $manualDelete = $pdo->prepare($manualDeleteSql);
        $manualDelete->execute($manualDeleteParams);

        $orderChanged = 0;

        if ($hasAutomationOrders) {
            // A failed/unknown automation order becomes retryable only now that
            // its corresponding GIB draft deletion is confirmed.
            $orderParams = $uuids;
            if ($packageIds !== []) {
                $packagePlaceholders = implode(',', array_fill(0, count($packageIds), '?'));
                $orderSql = "UPDATE automation_orders
                    SET invoice_uuid = NULL, state = 'failed',
                        error_message = 'GIB taslagi dogrulanmis olarak silindi; yeniden kesim acilabilir.'
                    WHERE state IN ('failed', 'creation_unknown')
                      AND (invoice_uuid IN ({$placeholders})
                           OR (shipment_package_id IN ({$packagePlaceholders})
                               AND (invoice_uuid IS NULL OR invoice_uuid = '' OR invoice_uuid IN ({$placeholders}))))";
                $orderClear = $pdo->prepare($orderSql);
                $orderParams = array_merge($uuids, $packageIds, $uuids);
            } else {
                $orderSql = "UPDATE automation_orders
                    SET invoice_uuid = NULL, state = 'failed',
                        error_message = 'GIB taslagi dogrulanmis olarak silindi; yeniden kesim acilabilir.'
                    WHERE state IN ('failed', 'creation_unknown')
                      AND invoice_uuid IN ({$placeholders})";
                $orderClear = $pdo->prepare($orderSql);
            }
            $orderClear->execute($orderParams);
            $orderChanged = (int) $orderClear->rowCount();
        }
        $reconciledCount = (int) $queueDelete->rowCount()
            + (int) $claimDelete->rowCount()
            + (int) $manualDelete->rowCount()
            + $orderChanged;
        $pdo->commit();
        return true;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $error = $e->getMessage();
        return false;
    }
}

function listGibTrendyolInvoiceQueue(array $dbConfig, array $filters = [], int $limit = 200, ?string &$error = null): array
{
    $pdo = getTrendyolPdo($dbConfig, $error);
    if (!$pdo) return [];
    $limit = max(1, min(2000, $limit));
    $where = [];
    $params = [];

    // Cleanup archives presentation rows but never removes the fiscal
    // package/UUID evidence used for duplicate prevention.
    $where[] = 'archived = 0';

    if (!empty($filters['only_pending'])) {
        $where[] = 'downloaded_at IS NULL';
    }
    if (isset($filters['signed'])) {
        $where[] = 'signed = ?';
        $params[] = (int) $filters['signed'];
    }

    $sql = 'SELECT uuid, shipment_package_id, order_number, line_count, created_at, downloaded_at, pdf_path, signed, last_error
            FROM gib_trendyol_invoice_queue';
    if ($where) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }
    $sql .= ' ORDER BY created_at DESC LIMIT ' . $limit;

    try {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return is_array($rows) ? $rows : [];
    } catch (PDOException $e) {
        $error = $e->getMessage();
        return [];
    }
}

function getGibTrendyolQueueByPackageId(array $dbConfig, int $shipmentPackageId, ?string &$error = null): ?array
{
    $pdo = getTrendyolPdo($dbConfig, $error);
    if (!$pdo) return null;
    try {
        $stmt = $pdo->prepare('SELECT uuid, shipment_package_id, order_number, line_count, created_at, downloaded_at, pdf_path, signed, last_error
            FROM gib_trendyol_invoice_queue
            WHERE shipment_package_id = ?
            ORDER BY created_at DESC
            LIMIT 1');
        $stmt->execute([(int) $shipmentPackageId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    } catch (PDOException $e) {
        $error = $e->getMessage();
        return null;
    }
}

function markGibTrendyolQueueResult(array $dbConfig, string $uuid, ?string $pdfPath, bool $signed, ?string $lastError, ?string &$error = null): bool
{
    $pdo = getTrendyolPdo($dbConfig, $error);
    if (!$pdo) return false;
    try {
        $stmt = $pdo->prepare('UPDATE gib_trendyol_invoice_queue
            SET downloaded_at = :downloaded_at,
                pdf_path = :pdf_path,
                signed = :signed,
                archived = 0,
                last_error = :last_error
            WHERE uuid = :uuid');
        return $stmt->execute([
            ':downloaded_at' => $pdfPath ? (new DateTimeImmutable())->format('Y-m-d H:i:s') : null,
            ':pdf_path' => $pdfPath,
            ':signed' => $signed ? 1 : 0,
            ':last_error' => $lastError,
            ':uuid' => $uuid,
        ]);
    } catch (PDOException $e) {
        $error = $e->getMessage();
        return false;
    }
}

function clearDownloadedGibTrendyolInvoiceQueue(array $dbConfig, ?string &$error = null): int
{
    $pdo = getTrendyolPdo($dbConfig, $error);
    if (!$pdo) return 0;
    try {
        $stmt = $pdo->prepare('UPDATE gib_trendyol_invoice_queue
            SET archived = 1 WHERE downloaded_at IS NOT NULL AND archived = 0');
        $stmt->execute();
        return (int) $stmt->rowCount();
    } catch (PDOException $e) {
        $error = $e->getMessage();
        return 0;
    }
}

function archiveGibTrendyolInvoiceQueue(array $dbConfig, ?string &$error = null): int
{
    $pdo = getTrendyolPdo($dbConfig, $error);
    if (!$pdo) return 0;
    try {
        $stmt = $pdo->prepare('UPDATE gib_trendyol_invoice_queue SET archived = 1 WHERE archived = 0');
        $stmt->execute();
        return (int) $stmt->rowCount();
    } catch (PDOException $e) {
        $error = $e->getMessage();
        return 0;
    }
}

function deleteGibTrendyolQueueRow(array $dbConfig, string $uuid, ?string &$error = null): bool
{
    $pdo = getTrendyolPdo($dbConfig, $error);
    if (!$pdo) return false;
    try {
        // Historical callers used this as a presentation cleanup. Preserve the
        // UUID/package record; physical deletion is reserved for the verified
        // GIB draft-deletion reconciliation transaction above.
        $stmt = $pdo->prepare('UPDATE gib_trendyol_invoice_queue SET archived = 1 WHERE uuid = :uuid');
        return $stmt->execute([':uuid' => $uuid]);
    } catch (PDOException $e) {
        $error = $e->getMessage();
        return false;
    }
}

function markGibTrendyolQueueSigned(array $dbConfig, array $uuids, ?string &$error = null): int
{
    $pdo = getTrendyolPdo($dbConfig, $error);
    if (!$pdo) return 0;
    $uuids = array_values(array_filter(array_map('strval', $uuids), static fn ($v) => trim($v) !== ''));
    if (empty($uuids)) return 0;
    try {
        $placeholders = implode(',', array_fill(0, count($uuids), '?'));
        $stmt = $pdo->prepare("UPDATE gib_trendyol_invoice_queue
            SET signed = 1, last_error = NULL
            WHERE uuid IN ({$placeholders})");
        $stmt->execute($uuids);
        return (int) $stmt->rowCount();
    } catch (PDOException $e) {
        $error = $e->getMessage();
        return 0;
    }
}

function areGibTrendyolQueueRowsSigned(array $dbConfig, array $uuids, ?string &$error = null): bool
{
    $error = null;
    $uuids = array_values(array_unique(array_filter(array_map(
        static fn (mixed $uuid): string => trim((string) $uuid),
        $uuids
    ))));
    if ($uuids === []) {
        $error = 'Dogrulanacak UUID yok.';
        return false;
    }
    $pdo = getTrendyolPdo($dbConfig, $error);
    if (!$pdo) return false;
    try {
        $placeholders = implode(',', array_fill(0, count($uuids), '?'));
        $stmt = $pdo->prepare("SELECT COUNT(DISTINCT uuid)
            FROM gib_trendyol_invoice_queue
            WHERE signed = 1 AND uuid IN ({$placeholders})");
        $stmt->execute($uuids);
        return (int) $stmt->fetchColumn() === count($uuids);
    } catch (PDOException $e) {
        $error = $e->getMessage();
        return false;
    }
}

/**
 * Trendyol cache tables cleanup.
 * Clears ONLY order/package tables; keeps trendyol_config intact.
 */
function clearTrendyolOrdersCache(array $dbConfig, ?string &$error = null): bool
{
    $pdo = getTrendyolPdo($dbConfig, $error);
    if (!$pdo) {
        return false;
    }
    try {
        /**
         * IMPORTANT (MySQL): TRUNCATE does an implicit commit and cannot be used
         * safely inside a transaction. That's why we intentionally do NOT wrap
         * this in beginTransaction/commit.
         */
        // Lines first (child), then packages (parent)
        try {
            $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
        } catch (PDOException) {
            // ignore (no FK checks support)
        }

        try {
            $pdo->exec('TRUNCATE TABLE trendyol_package_lines');
        } catch (PDOException) {
            $pdo->exec('DELETE FROM trendyol_package_lines');
        }

        try {
            $pdo->exec('TRUNCATE TABLE trendyol_packages');
        } catch (PDOException) {
            $pdo->exec('DELETE FROM trendyol_packages');
        }

        try {
            $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
        } catch (PDOException) {
            // ignore
        }

        return true;
    } catch (Exception $e) {
        $error = $e->getMessage();
        return false;
    }
}

function saveTrendyolOrders(array $dbConfig, array $orders, ?string &$error = null): bool
{
    $pdo = getTrendyolPdo($dbConfig, $error);
    if (!$pdo) {
        return false;
    }
    try {
        // Best-effort schema migrations (for existing installs)
        try {
            $pdo->exec('ALTER TABLE trendyol_packages ADD COLUMN last_modified_date BIGINT NULL');
        } catch (PDOException) {
            // ignore if exists
        }

        $pdo->beginTransaction();
        $pkgStmt = $pdo->prepare('INSERT INTO trendyol_packages
            (shipment_package_id, order_number, status, package_total_price, order_date, last_modified_date, customer_name, raw_json, updated_at)
            VALUES (:shipment_package_id, :order_number, :status, :package_total_price, :order_date, :last_modified_date, :customer_name, :raw_json, :updated_at)
            ON DUPLICATE KEY UPDATE
                order_number = VALUES(order_number),
                status = VALUES(status),
                package_total_price = VALUES(package_total_price),
                order_date = VALUES(order_date),
                last_modified_date = VALUES(last_modified_date),
                customer_name = VALUES(customer_name),
                raw_json = VALUES(raw_json),
                updated_at = VALUES(updated_at)');
        $delLinesStmt = $pdo->prepare('DELETE FROM trendyol_package_lines WHERE shipment_package_id = :shipment_package_id');
        $lineStmt = $pdo->prepare('INSERT INTO trendyol_package_lines
            (line_id, shipment_package_id, product_name, quantity, line_unit_price, vat_rate, merchant_sku, barcode, raw_json, updated_at)
            VALUES (:line_id, :shipment_package_id, :product_name, :quantity, :line_unit_price, :vat_rate, :merchant_sku, :barcode, :raw_json, :updated_at)
            ON DUPLICATE KEY UPDATE
                product_name = VALUES(product_name),
                quantity = VALUES(quantity),
                line_unit_price = VALUES(line_unit_price),
                vat_rate = VALUES(vat_rate),
                merchant_sku = VALUES(merchant_sku),
                barcode = VALUES(barcode),
                raw_json = VALUES(raw_json),
                updated_at = VALUES(updated_at)');
        $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');

        foreach ($orders as $order) {
            $shipmentPackageId = (int) ($order['shipmentPackageId'] ?? 0);
            if ($shipmentPackageId <= 0) {
                continue;
            }
            $customerName = trim(
                (string) ($order['customerFirstName'] ?? '') . ' ' . (string) ($order['customerLastName'] ?? '')
            );
            $pkgStmt->execute([
                ':shipment_package_id' => $shipmentPackageId,
                ':order_number' => (string) ($order['orderNumber'] ?? ''),
                ':status' => (string) ($order['shipmentPackageStatus'] ?? $order['status'] ?? ''),
                ':package_total_price' => $order['packageTotalPrice'] ?? $order['totalPrice'] ?? null,
                ':order_date' => $order['orderDate'] ?? null,
                ':last_modified_date' => $order['lastModifiedDate'] ?? null,
                ':customer_name' => $customerName,
                ':raw_json' => json_encode($order, JSON_UNESCAPED_UNICODE),
                ':updated_at' => $now,
            ]);
            $delLinesStmt->execute([':shipment_package_id' => $shipmentPackageId]);
            foreach (($order['lines'] ?? []) as $line) {
                $lineId = (int) ($line['lineId'] ?? $line['id'] ?? 0);
                if ($lineId <= 0) {
                    continue;
                }
                $lineStmt->execute([
                    ':line_id' => $lineId,
                    ':shipment_package_id' => $shipmentPackageId,
                    ':product_name' => (string) ($line['productName'] ?? ''),
                    ':quantity' => $line['quantity'] ?? null,
                    ':line_unit_price' => $line['lineUnitPrice'] ?? $line['price'] ?? null,
                    ':vat_rate' => $line['vatRate'] ?? null,
                    ':merchant_sku' => (string) ($line['merchantSku'] ?? ''),
                    ':barcode' => (string) ($line['barcode'] ?? ''),
                    ':raw_json' => json_encode($line, JSON_UNESCAPED_UNICODE),
                    ':updated_at' => $now,
                ]);
            }
        }
        $pdo->commit();
        return true;
    } catch (PDOException $e) {
        $pdo->rollBack();
        $error = $e->getMessage();
        return false;
    }
}

function loadTrendyolCachedOrders(array $dbConfig, array $filters, int $limit = 200, ?string &$error = null): array
{
    $pdo = getTrendyolPdo($dbConfig, $error);
    if (!$pdo) {
        return [];
    }
    // allow larger cache reads (UI default 1000); keep a sane upper bound
    $limit = max(1, min(5000, $limit));
    $where = [];
    $params = [];
    if (!empty($filters['status'])) {
        $where[] = 'status IN (' . implode(',', array_fill(0, count($filters['status']), '?')) . ')';
        foreach ($filters['status'] as $st) {
            $params[] = $st;
        }
    }
    if (!empty($filters['orderNumber'])) {
        $where[] = 'order_number = ?';
        $params[] = $filters['orderNumber'];
    }
    if (!empty($filters['shipmentPackageId'])) {
        $where[] = 'shipment_package_id = ?';
        $params[] = (int) $filters['shipmentPackageId'];
    }
    if (!empty($filters['startDate']) || !empty($filters['endDate'])) {
        $field = ($filters['dateField'] ?? 'orderDate') === 'lastModifiedDate' ? 'last_modified_date' : 'order_date';
        $dateField = ($filters['dateField'] ?? 'orderDate') === 'lastModifiedDate'
            ? 'lastModifiedDate'
            : 'orderDate';
        if (!empty($filters['startDate'])) {
            $where[] = $field . ' >= ?';
            $params[] = trendyolFilterBoundaryForField((int) $filters['startDate'], $dateField);
        }
        if (!empty($filters['endDate'])) {
            $where[] = $field . ' <= ?';
            $params[] = trendyolFilterBoundaryForField((int) $filters['endDate'], $dateField);
        }
    }
    $sql = 'SELECT raw_json FROM trendyol_packages';
    if ($where) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }
    $sql .= ' ORDER BY updated_at DESC LIMIT ' . $limit;
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $orders = [];
    foreach ($rows as $row) {
        $decoded = json_decode($row['raw_json'] ?? '', true);
        if (is_array($decoded)) {
            $orders[] = $decoded;
        }
    }
    return $orders;
}

function upsertTrendyolInvoiceUpload(array $dbConfig, int $shipmentPackageId, string $baseUrl, string $filename, $response, ?string &$error = null): bool
{
    $pdo = getTrendyolPdo($dbConfig, $error);
    if (!$pdo) return false;
    try {
        $stmt = $pdo->prepare('INSERT INTO trendyol_invoice_uploads
            (shipment_package_id, uploaded_at, base_url, filename, response_json)
            VALUES (:shipment_package_id, :uploaded_at, :base_url, :filename, :response_json)
            ON DUPLICATE KEY UPDATE
                uploaded_at = VALUES(uploaded_at),
                base_url = VALUES(base_url),
                filename = VALUES(filename),
                response_json = VALUES(response_json)');
        return $stmt->execute([
            ':shipment_package_id' => $shipmentPackageId,
            ':uploaded_at' => (new DateTimeImmutable())->format('Y-m-d H:i:s'),
            ':base_url' => $baseUrl,
            ':filename' => $filename,
            ':response_json' => json_encode($response, JSON_UNESCAPED_UNICODE),
        ]);
    } catch (PDOException $e) {
        $error = $e->getMessage();
        return false;
    }
}

/**
 * Returns a set (associative array) of locally "invoice uploaded" package ids.
 * Key: shipment_package_id (string), Value: true
 */
function loadTrendyolInvoiceUploadSet(array $dbConfig, ?string &$error = null): array
{
    $pdo = getTrendyolPdo($dbConfig, $error);
    if (!$pdo) return [];
    try {
        $stmt = $pdo->query('SELECT shipment_package_id FROM trendyol_invoice_uploads');
        $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
        $set = [];
        foreach ($rows as $r) {
            $pid = (string) ($r['shipment_package_id'] ?? '');
            if ($pid !== '') $set[$pid] = true;
        }
        return $set;
    } catch (PDOException $e) {
        $error = $e->getMessage();
        return [];
    }
}

/**
 * Best-effort detection whether a Trendyol order/package is already invoiced.
 * Sources:
 * - invoiceLink (non-empty)
 * - packageHistories contains status "Invoiced"
 * - shipmentPackageStatus/status equals "Invoiced"
 */
function trendyolOrderHasInvoiceMarker(array $order): bool
{
    $invoiceLink = trim((string) ($order['invoiceLink'] ?? ''));
    if ($invoiceLink !== '') {
        return true;
    }
    $st = (string) ($order['shipmentPackageStatus'] ?? $order['status'] ?? '');
    if (strcasecmp($st, 'Invoiced') === 0) {
        return true;
    }
    $hist = $order['packageHistories'] ?? null;
    if (is_array($hist)) {
        foreach ($hist as $h) {
            $hs = (string) ($h['status'] ?? '');
            if (strcasecmp($hs, 'Invoiced') === 0) {
                return true;
            }
        }
    }
    return false;
}

$storedTrendyol = loadTrendyolConfig($dbConfig, $dbLastError);
if (!empty($storedTrendyol)) {
    $config['trendyol'] = array_merge($config['trendyol'], $storedTrendyol);
}

$storedGib = loadGibConfig($dbConfig, $dbLastError);
if (!empty($storedGib)) {
    $mode = strtolower(trim((string) ($storedGib['mode'] ?? '')));
    if (in_array($mode, ['test', 'prod'], true)) {
        $config['mode'] = $mode;
    }
    if (isset($storedGib['username'])) {
        $config['username'] = (string) $storedGib['username'];
    }
    if (isset($storedGib['password'])) {
        $config['password'] = (string) $storedGib['password'];
    }
}

function createGib(DocumentType $type, array $config, ?string &$errorMessage = null): ?Gib
{
    try {
        $gib = new Gib($type);
        if ($config['mode'] === 'prod') {
            $username = $config['username'] ?? '';
            $password = $config['password'] ?? '';
            if (!$username || !$password) {
                throw new InvalidArgumentException('Gerçek kullanım için kullanıcı kodu ve parola gerekli.');
            }
            $gib->setCredentials($username, $password);
        } else {
            // TEST MODE NOTES:
            // Gib::setTestCredentials() without args fetches a "suggested" test user from GİB,
            // which can change over time. To keep seeing previously created drafts in the
            // test portal, we pin the chosen test user (and token) in session.
            if (session_status() !== PHP_SESSION_ACTIVE) {
                session_start();
            }
            $sessionKey = 'gib_test_' . $type->value;
            $saved = $_SESSION[$sessionKey] ?? null;
            if (is_array($saved) && !empty($saved['username']) && !empty($saved['password'])) {
                $gib->setTestCredentials((string) $saved['username'], (string) $saved['password']);
                // Always refresh token for the same pinned test user (token may expire).
                $gib = $gib->login();
                $_SESSION[$sessionKey] = [
                    'username' => (string) $saved['username'],
                    'password' => (string) $saved['password'],
                    'token' => $gib->getToken(),
                ];
                return $gib;
            }

            $gib->setTestCredentials();
            $gib = $gib->login();
            $creds = $gib->getCredentials();
            $_SESSION[$sessionKey] = [
                'username' => (string) ($creds['username'] ?? ''),
                'password' => (string) ($creds['password'] ?? ''),
                'token' => $gib->getToken(),
            ];
            return $gib;
        }
        return $gib->login();
    } catch (Exception $e) {
        $errorMessage = $e->getMessage();
        return null;
    }
}

function parseUuidList(string $input): array
{
    $parts = preg_split('/[\s,]+/', trim($input));
    return array_values(array_filter($parts ?? [], fn ($val) => $val !== ''));
}

/**
 * Parse optional reconciliation lines in the form UUID=shipmentPackageId.
 * These links are required only when a correlation-unknown claim has no UUID.
 *
 * @return array<string, int>
 */
function parseGibTrendyolDeletionPackageLinks(string $input, array $deleteUuids): array
{
    $input = trim($input);
    if ($input === '') return [];

    $links = [];
    foreach (preg_split('/[\r\n;,]+/', $input) ?: [] as $line) {
        $line = trim($line);
        if ($line === '') continue;
        if (preg_match('/^([^=:\s]+)\s*(?:=|:)\s*([1-9][0-9]*)$/', $line, $match) !== 1) {
            throw new InvalidArgumentException(
                'Gecersiz UUID-paket eslemesi: ' . $line . ' (beklenen: UUID=shipmentPackageId)'
            );
        }
        $uuid = trim($match[1]);
        $packageId = (int) $match[2];
        foreach ($links as $knownUuid => $knownPackageId) {
            if (strcasecmp($knownUuid, $uuid) === 0 && $knownPackageId !== $packageId) {
                throw new InvalidArgumentException('Ayni UUID iki farkli paketle eslestirilemez: ' . $uuid);
            }
        }
        $links[$uuid] = $packageId;
    }

    $error = null;
    $normalized = normalizeGibTrendyolDeletionInputs($deleteUuids, $links, $error);
    if ($normalized === null) {
        throw new InvalidArgumentException($error ?? 'UUID-paket eslemesi gecersiz.');
    }
    return $normalized['links'];
}

/**
 * Parse optional reconciliation lines in the form UUID=requestToken.
 * The token is shown only after a plain/manual create result becomes uncertain.
 *
 * @return array<string, string>
 */
function parseGibManualDeletionRequestLinks(string $input, array $deleteUuids): array
{
    $input = trim($input);
    if ($input === '') return [];

    $links = [];
    foreach (preg_split('/[\r\n;,]+/', $input) ?: [] as $line) {
        $line = trim($line);
        if ($line === '') continue;
        if (preg_match('/^([^=:\s]+)\s*(?:=|:)\s*([a-f0-9]{48})$/i', $line, $match) !== 1) {
            throw new InvalidArgumentException(
                'Gecersiz UUID-manuel claim eslemesi: ' . $line . ' (beklenen: UUID=requestToken)'
            );
        }
        $uuid = trim($match[1]);
        $token = strtolower($match[2]);
        foreach ($links as $knownUuid => $knownToken) {
            if (strcasecmp($knownUuid, $uuid) === 0 && !hash_equals($knownToken, $token)) {
                throw new InvalidArgumentException(
                    'Ayni UUID iki farkli manuel claim anahtariyla eslestirilemez: ' . $uuid
                );
            }
        }
        $links[$uuid] = $token;
    }

    $error = null;
    $normalizedUuids = normalizeGibTrendyolDeletionInputs($deleteUuids, [], $error);
    if ($normalizedUuids === null) {
        throw new InvalidArgumentException($error ?? 'Silme UUID listesi gecersiz.');
    }
    $normalized = normalizeGibManualDeletionLinks($normalizedUuids['uuids'], $links, $error);
    if ($normalized === null) {
        throw new InvalidArgumentException($error ?? 'UUID-manuel claim eslemesi gecersiz.');
    }
    return $normalized;
}

function setResult(&$result, &$resultTitle, &$resultFormat, $data, string $title, string $format = 'json'): void
{
    $result = $data;
    $resultTitle = $title;
    $resultFormat = $format;
}

function toTrendyolTimestamp(?string $value): ?int
{
    $value = trim((string) $value);
    if ($value === '') {
        return null;
    }
    if (ctype_digit($value)) {
        return strlen($value) > 10 ? (int) $value : ((int) $value * 1000);
    }
    $value = normalizeTrendyolDateString($value);
    if ($value === '') {
        return null;
    }
    try {
        $dt = new DateTime($value . ' 00:00:00', new DateTimeZone('Europe/Istanbul'));
        return (int) ($dt->getTimestamp() * 1000);
    } catch (Exception) {
        return null;
    }
}

/**
 * Tarih metnini Y-m-d'ye çevirir. API/form hem Y-m-d hem d.m.Y gönderebilir.
 * @return string Y-m-d veya boş
 */
function normalizeTrendyolDateString(?string $value): string
{
    $value = trim((string) preg_replace('/\s+/', ' ', $value));
    if ($value === '') {
        return '';
    }
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
        return $value;
    }
    if (preg_match('/^(\d{1,2})[.\/](\d{1,2})[.\/](\d{4})$/', $value, $m)) {
        return $m[3] . '-' . str_pad($m[2], 2, '0', STR_PAD_LEFT) . '-' . str_pad($m[1], 2, '0', STR_PAD_LEFT);
    }
    return $value;
}

function parseTrendyolCalendarDate(?string $value, ?DateTimeZone $timezone = null): ?DateTimeImmutable
{
    $value = normalizeTrendyolDateString($value);
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
        return null;
    }
    $timezone ??= new DateTimeZone('Europe/Istanbul');
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, $timezone);
    $errors = DateTimeImmutable::getLastErrors();
    if (!$date || ($errors !== false && ((int) $errors['warning_count'] > 0 || (int) $errors['error_count'] > 0))) {
        return null;
    }
    return $date->format('Y-m-d') === $value ? $date : null;
}

function trendyolSubtractCalendarMonthsClamped(DateTimeImmutable $date, int $months): DateTimeImmutable
{
    $months = max(0, $months);
    $originalDay = (int) $date->format('d');
    $targetMonth = $date->setDate(
        (int) $date->format('Y'),
        (int) $date->format('m'),
        1
    )->modify("-{$months} months");
    $targetDay = min($originalDay, (int) $targetMonth->format('t'));
    return $targetMonth->setDate(
        (int) $targetMonth->format('Y'),
        (int) $targetMonth->format('m'),
        $targetDay
    );
}

/**
 * Validate the classic endpoint contract: both dates together, maximum 14 days,
 * and no data older than Trendyol's one-month classic history window.
 */
function validateTrendyolLegacyDateRange(?string $startValue, ?string $endValue): ?string
{
    $startRaw = trim((string) $startValue);
    $endRaw = trim((string) $endValue);
    if ($startRaw === '' && $endRaw === '') {
        return null;
    }
    if ($startRaw === '' || $endRaw === '') {
        return 'Başlangıç ve bitiş tarihleri birlikte girilmelidir.';
    }

    $timezone = new DateTimeZone('Europe/Istanbul');
    $start = parseTrendyolCalendarDate($startRaw, $timezone);
    $end = parseTrendyolCalendarDate($endRaw, $timezone);
    if (!$start || !$end) {
        return 'Tarih formatı veya takvim günü geçersiz.';
    }
    if ($start > $end) {
        return 'Başlangıç tarihi bitiş tarihinden büyük olamaz.';
    }

    $days = (int) $start->diff($end)->days + 1;
    if ($days > 14) {
        return 'Trendyol sipariş servisi tek sorguda en fazla 14 günlük tarih aralığı kabul eder.';
    }

    $today = new DateTimeImmutable('today', $timezone);
    if ($end > $today) {
        return 'Bitiş tarihi bugünden ileri olamaz.';
    }
    if ($start < $today->modify('-30 days')) {
        return 'Klasik Trendyol sipariş servisi yalnızca son bir aylık veriye erişir.';
    }
    return null;
}

/**
 * Validate the stream endpoint contract: both dates together, at most 14
 * calendar days, and no data outside its documented three-month history.
 */
function validateTrendyolStreamDateRange(?string $startValue, ?string $endValue): ?string
{
    $startRaw = trim((string) $startValue);
    $endRaw = trim((string) $endValue);
    if ($startRaw === '' && $endRaw === '') {
        return null;
    }
    if ($startRaw === '' || $endRaw === '') {
        return 'Başlangıç ve bitiş tarihleri birlikte girilmelidir.';
    }

    $timezone = new DateTimeZone('Europe/Istanbul');
    $start = parseTrendyolCalendarDate($startRaw, $timezone);
    $end = parseTrendyolCalendarDate($endRaw, $timezone);
    if (!$start || !$end) {
        return 'Tarih formatı veya takvim günü geçersiz.';
    }
    if ($start > $end) {
        return 'Başlangıç tarihi bitiş tarihinden büyük olamaz.';
    }

    $days = (int) $start->diff($end)->days + 1;
    if ($days > 14) {
        return 'Trendyol stream servisi tek akışta en fazla 14 günlük tarih aralığı kabul eder.';
    }

    $today = new DateTimeImmutable('today', $timezone);
    if ($end > $today) {
        return 'Bitiş tarihi bugünden ileri olamaz.';
    }
    if ($start < trendyolSubtractCalendarMonthsClamped($today, 3)) {
        return 'Trendyol stream servisi yalnızca son üç aylık veriye erişir.';
    }
    return null;
}

/** Seçilen günün sonu (23:59:59.999) İstanbul, ms. Yerel filtre ve API bitiş tarihi için kullanılır. */
function toTrendyolTimestampEndOfDay(?string $value): ?int
{
    $value = normalizeTrendyolDateString($value);
    if ($value === '') {
        return null;
    }
    try {
        $tz = new DateTimeZone('Europe/Istanbul');
        $dt = new DateTime($value . ' 23:59:59', $tz);
        return (int) ($dt->getTimestamp() * 1000 + 999);
    } catch (Exception) {
        return null;
    }
}

/**
 * Trendyol API'ye gönderilecek tarih aralığı.
 * API: startDate/endDate = Unix timestamp milisaniye (int64).
 * Sipariş tarihi "TR yerel = UTC" saklandığı için aralık UTC gün sınırlarıyla verilir.
 */
function toTrendyolApiDateRange(?string $startStr, ?string $endStr): array
{
    $startStr = normalizeTrendyolDateString($startStr);
    $endStr = normalizeTrendyolDateString($endStr);
    $startMs = null;
    $endMs = null;
    $utc = new DateTimeZone('UTC');
    try {
        if ($startStr !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $startStr)) {
            $dt = new DateTime($startStr . ' 00:00:00', $utc);
            $startMs = (int) ($dt->getTimestamp() * 1000);
        }
        if ($endStr !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $endStr)) {
            $dt = new DateTime($endStr . ' 23:59:59', $utc);
            $endMs = (int) ($dt->getTimestamp() * 1000 + 999);
        }
    } catch (Exception) {
        return ['start' => null, 'end' => null];
    }
    return ['start' => $startMs, 'end' => $endMs];
}

function trendyolNormalizeTimestampForFilter(int $timestampMs, string $dateField): int
{
    return $dateField === 'orderDate'
        ? $timestampMs - (3 * 60 * 60 * 1000)
        : $timestampMs;
}

function trendyolFilterBoundaryForField(int $localTimestampMs, string $dateField): int
{
    return $dateField === 'orderDate'
        ? $localTimestampMs + (3 * 60 * 60 * 1000)
        : $localTimestampMs;
}

/** Trendyol legacy orderDate is a GMT+3 wall-clock-shifted millisecond scalar. */
function trendyolOrderDateParts(?int $timestampMs): array
{
    if (!$timestampMs) {
        $now = new DateTimeImmutable('now', new DateTimeZone('Europe/Istanbul'));
        return [$now->format('d/m/Y'), $now->format('H:i:s')];
    }
    $utc = new DateTimeImmutable('@' . (int) floor($timestampMs / 1000), new DateTimeZone('UTC'));
    $istanbul = new DateTimeZone('Europe/Istanbul');
    $utc = $utc->modify('-3 hours');
    $dt = $utc->setTimezone($istanbul);
    return [$dt->format('d/m/Y'), $dt->format('H:i:s')];
}

/** lastModifiedDate and stream date fields use standard Unix milliseconds. */
function trendyolUnixDateParts(?int $timestampMs): array
{
    if (!$timestampMs) {
        $now = new DateTimeImmutable('now', new DateTimeZone('Europe/Istanbul'));
        return [$now->format('d/m/Y'), $now->format('H:i:s')];
    }
    $date = (new DateTimeImmutable('@' . (int) floor($timestampMs / 1000)))
        ->setTimezone(new DateTimeZone('Europe/Istanbul'));
    return [$date->format('d/m/Y'), $date->format('H:i:s')];
}

/** Backward-compatible alias for call sites that format orderDate. */
function trendyolDateParts(?int $timestampMs): array
{
    return trendyolOrderDateParts($timestampMs);
}

/**
 * Build the paired GIB order reference from Trendyol source data.
 *
 * GIB expects the order number and order date together when an order reference
 * is present. If either source value is missing, omit both instead of inventing
 * an order date from the current clock.
 *
 * @return array{siparisNumarasi:string,siparisTarihi:string}
 */
function trendyolGibOrderReferenceFields(array $order): array
{
    $orderNumber = trim((string) ($order['orderNumber'] ?? ''));
    $orderDateRaw = $order['orderDate'] ?? null;

    if ($orderNumber === '' || (!is_int($orderDateRaw) && !is_float($orderDateRaw) && !is_string($orderDateRaw))) {
        return ['siparisNumarasi' => '', 'siparisTarihi' => ''];
    }

    $orderDateText = trim((string) $orderDateRaw);
    if ($orderDateText === '' || !is_numeric($orderDateText)) {
        return ['siparisNumarasi' => '', 'siparisTarihi' => ''];
    }

    $orderDateMs = (int) $orderDateText;
    if ($orderDateMs <= 0) {
        return ['siparisNumarasi' => '', 'siparisTarihi' => ''];
    }

    [$orderDate] = trendyolDateParts($orderDateMs);
    return [
        'siparisNumarasi' => $orderNumber,
        'siparisTarihi' => $orderDate,
    ];
}

function readExcelRows(string $xlsxPath, ?string &$error = null): array
{
    $python = 'python';
    $script = __DIR__ . '/tools/excel_to_json.py';
    $cmd = $python . ' ' . escapeshellarg($script) . ' ' . escapeshellarg($xlsxPath);
    $out = shell_exec($cmd);
    if (!$out) {
        $error = 'Excel okunamadı (python çıktısı boş).';
        return [];
    }
    $decoded = json_decode($out, true);
    if (!is_array($decoded) || !($decoded['ok'] ?? false)) {
        $error = is_array($decoded) ? (string) ($decoded['error'] ?? 'Bilinmeyen hata') : 'JSON parse hatası (python çıktısı geçersiz/encoding sorunu).';
        return [];
    }
    $rows = $decoded['rows'] ?? [];
    return is_array($rows) ? $rows : [];
}

function parseTrDateTime(?string $value): ?DateTimeImmutable
{
    $value = trim((string) $value);
    if ($value === '') {
        return null;
    }
    // Common format in your Excel: "01.01.2026 00:48"
    $tz = new DateTimeZone('Europe/Istanbul');
    $dt = DateTimeImmutable::createFromFormat('d.m.Y H:i', $value, $tz);
    if ($dt instanceof DateTimeImmutable) {
        return $dt;
    }
    $dt = DateTimeImmutable::createFromFormat('d.m.Y H:i:s', $value, $tz);
    if ($dt instanceof DateTimeImmutable) {
        return $dt;
    }
    try {
        return new DateTimeImmutable($value, $tz);
    } catch (Exception) {
        return null;
    }
}

/**
 * Shared HTTP path for both classic shipment packages and the cursor stream.
 * Every attempt (including retries) obtains a process-safe seller permit first.
 */
function trendyolOrderApiGet(
    string $resource,
    array $query,
    array $config,
    int $minimumIntervalMs,
    ?string &$error = null,
    ?array $dbConfig = null
): ?array {
    $error = null;
    $trendyol = $config['trendyol'] ?? [];
    $sellerId = trim((string) ($trendyol['sellerId'] ?? ''));
    $apiKey = trim((string) ($trendyol['apiKey'] ?? ''));
    $apiSecret = trim((string) ($trendyol['apiSecret'] ?? ''));
    $baseUrl = rtrim((string) ($trendyol['baseUrl'] ?? ''), '/');
    if ($sellerId === '' || $apiKey === '' || $apiSecret === '' || $baseUrl === '') {
        $error = 'Trendyol API ayarları eksik. Lütfen sellerId, apiKey ve apiSecret değerlerini giriniz.';
        return null;
    }
    if ($dbConfig === null) {
        $error = 'Trendyol güvenli istek kotası için veritabanı yapılandırması bulunamadı.';
        return null;
    }

    $pdoError = null;
    $ratePdo = getTrendyolPdo($dbConfig, $pdoError);
    if (!$ratePdo) {
        $error = 'Trendyol güvenli istek kotası başlatılamadı: ' . ($pdoError ?: 'veritabanına bağlanılamadı.');
        return null;
    }

    $baseHost = strtolower((string) (parse_url($baseUrl, PHP_URL_HOST) ?: $baseUrl));
    $serviceGroup = 'shipment-packages-read';
    $bucketKey = trendyolRateLimitBucketKey($baseUrl, $sellerId, $serviceGroup);
    $query = array_filter($query, static fn ($value) => $value !== null && $value !== '');
    $client = new Client([
        'base_uri' => $baseUrl,
        'timeout' => 30,
        'http_errors' => false,
    ]);
    $auth = base64_encode($apiKey . ':' . $apiSecret);
    $userAgent = trendyolNormalizeUserAgent($sellerId, $trendyol['userAgent'] ?? '');
    $headers = [
        'Authorization' => 'Basic ' . $auth,
        'Accept' => 'application/json',
        'User-Agent' => $userAgent,
    ];
    $path = '/integration/order/sellers/' . rawurlencode($sellerId) . '/' . ltrim($resource, '/');
    $attempt = 0;
    $rateLimitRetries = 0;
    $maxAttempts = 3;

    while ($attempt < $maxAttempts) {
        $attempt++;
        $permitError = null;
        if (!trendyolAcquireApiPermit(
            $ratePdo,
            $bucketKey,
            $sellerId,
            $baseHost,
            $serviceGroup,
            $minimumIntervalMs,
            $permitError
        )) {
            $error = $permitError ?: 'Trendyol istek kotası için güvenli sıra alınamadı.';
            return null;
        }

        try {
            $response = $client->get($path, [
                'headers' => $headers,
                'query' => $query,
            ]);
        } catch (\GuzzleHttp\Exception\GuzzleException $e) {
            if ($attempt < $maxAttempts) {
                trendyolSleepMilliseconds(trendyolTransientRetryDelayMs($attempt));
                continue;
            }
            $error = 'Trendyol bağlantı hatası: ' . trim($e->getMessage());
            return null;
        } catch (Throwable $e) {
            $error = 'Trendyol bağlantı hatası: ' . $e->getMessage();
            return null;
        }

        $statusCode = $response->getStatusCode();
        $body = (string) $response->getBody();
        if ($statusCode >= 200 && $statusCode < 300) {
            $data = json_decode($body, true);
            if (!is_array($data)) {
                $error = 'Trendyol servisi geçerli JSON olmayan bir cevap döndürdü.';
                return null;
            }
            trendyolRegisterApiSuccess($ratePdo, $bucketKey);
            return $data;
        }

        if ($statusCode === 429) {
            $retryAfterMs = trendyolParseRetryAfterMs(
                $response->getHeaderLine('Retry-After'),
                (int) floor(microtime(true) * 1000)
            );
            $retryAfterMs = $retryAfterMs === null
                ? trendyolFallback429DelayMs(max(
                    $rateLimitRetries + 1,
                    trendyolGetConsecutive429($ratePdo, $bucketKey) + 1
                ))
                : min(86401250, $retryAfterMs + random_int(250, 1250));
            $cooldownError = null;
            trendyolRegisterApi429(
                $ratePdo,
                $bucketKey,
                $sellerId,
                $baseHost,
                $serviceGroup,
                $retryAfterMs,
                $cooldownError
            );
            if ($cooldownError !== null) {
                $error = $cooldownError;
                return null;
            }

            if ($attempt < $maxAttempts
                && $rateLimitRetries < 1
                && $retryAfterMs <= TRENDYOL_RATE_LIMIT_MAX_WAIT_MS) {
                $rateLimitRetries++;
                continue;
            }

            $error = 'HTTP 429 - Trendyol istek limiti aşıldı. Ortak istekler yaklaşık '
                . (int) ceil($retryAfterMs / 1000) . ' saniye duraklatıldı.';
            if ($body !== '') {
                $error .= ' | body: ' . mb_substr(strip_tags($body), 0, 400);
            }
            return null;
        }

        $transientStatuses = [408, 425, 500, 502, 503, 504];
        if (in_array($statusCode, $transientStatuses, true) && $attempt < $maxAttempts) {
            trendyolSleepMilliseconds(trendyolTransientRetryDelayMs($attempt));
            continue;
        }

        $error = "HTTP {$statusCode} - Trendyol sipariş servisi isteği reddetti.";
        if ($body !== '') {
            $error .= ' | body: ' . mb_substr(strip_tags($body), 0, 400);
        }
        return null;
    }

    $error = 'Trendyol sipariş servisi sınırlı deneme sonunda cevap vermedi.';
    return null;
}

function fetchTrendyolOrders(
    array $params,
    array $config,
    ?string &$error = null,
    ?array $dbConfig = null
): ?array {
    foreach (['startDate', 'endDate'] as $dateParameter) {
        if (isset($params[$dateParameter]) && $params[$dateParameter] !== '') {
            $params[$dateParameter] = (int) $params[$dateParameter];
        }
    }
    return trendyolOrderApiGet(
        'orders',
        $params,
        $config,
        TRENDYOL_CLASSIC_ORDER_INTERVAL_MS,
        $error,
        $dbConfig
    );
}

function fetchTrendyolOrderStream(
    array $params,
    array $config,
    ?string &$error = null,
    ?array $dbConfig = null
): ?array {
    foreach (['lastModifiedStartDate', 'lastModifiedEndDate'] as $dateParameter) {
        if (isset($params[$dateParameter]) && $params[$dateParameter] !== '') {
            $params[$dateParameter] = (int) $params[$dateParameter];
        }
    }
    if (!array_key_exists('nextCursor', $params)
        || $params['nextCursor'] === null
        || $params['nextCursor'] === '') {
        unset($params['nextCursor']);
    }
    return trendyolOrderApiGet(
        'orders/stream',
        $params,
        $config,
        TRENDYOL_STREAM_ORDER_INTERVAL_MS,
        $error,
        $dbConfig
    );
}

/**
 * Upload seller invoice file to Trendyol.
 * Endpoint: POST /integration/sellers/{sellerId}/seller-invoice-file
 * Multipart:
 * - shipmentPackageId (text)
 * - file (pdf/jpeg/png)
 * Optional (micro exports): invoiceNumber, invoiceDate
 */
function uploadTrendyolSellerInvoiceFile(
    array $config,
    string $shipmentPackageId,
    string $filePath,
    string $mimeType,
    string $filename,
    ?string $invoiceNumber = null,
    ?string $invoiceDate = null,
    ?string &$error = null
): ?array {
    $trendyol = $config['trendyol'] ?? [];
    $sellerId = trim((string) ($trendyol['sellerId'] ?? ''));
    $apiKey = trim((string) ($trendyol['apiKey'] ?? ''));
    $apiSecret = trim((string) ($trendyol['apiSecret'] ?? ''));
    $baseUrl = rtrim((string) ($trendyol['baseUrl'] ?? ''), '/');
    if ($sellerId === '' || $apiKey === '' || $apiSecret === '' || $baseUrl === '') {
        $error = 'Trendyol API ayarları eksik. Lütfen sellerId, apiKey ve apiSecret değerlerini giriniz.';
        return null;
    }
    if (!is_file($filePath)) {
        $error = 'Dosya bulunamadı.';
        return null;
    }

    try {
        $client = new Client([
            'base_uri' => $baseUrl,
            'timeout' => 60,
        ]);
        $auth = base64_encode($apiKey . ':' . $apiSecret);
        $defaultBrowserUa = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/122.0.0.0 Safari/537.36';
        $headers = [
            'Authorization' => 'Basic ' . $auth,
            'Accept' => 'application/json',
            'Accept-Language' => 'tr-TR,tr;q=0.9,en-US;q=0.8,en;q=0.7',
            'Cache-Control' => 'no-cache',
            'Pragma' => 'no-cache',
        ];
        // Official self-integration format: "{sellerId} - SelfIntegration".
        $ua = trendyolNormalizeUserAgent($sellerId, $trendyol['userAgent'] ?? '');
        // NOTE: Some environments (especially STAGE behind Cloudflare) may block non-browser-ish agents.
        // Keep the integration UA in DB, but fall back to a common browser UA if needed.
        $headers['User-Agent'] = $ua !== '' ? $ua : $defaultBrowserUa;

        $multipart = [
            [
                'name' => 'shipmentPackageId',
                'contents' => $shipmentPackageId,
            ],
        ];
        if ($invoiceNumber !== null && trim($invoiceNumber) !== '') {
            $multipart[] = [
                'name' => 'invoiceNumber',
                'contents' => trim($invoiceNumber),
            ];
        }
        if ($invoiceDate !== null && trim($invoiceDate) !== '') {
            $multipart[] = [
                'name' => 'invoiceDate',
                'contents' => trim($invoiceDate),
            ];
        }
        $multipart[] = [
            'name' => 'file',
            'contents' => fopen($filePath, 'rb'),
            'filename' => $filename,
            'headers' => [
                'Content-Type' => $mimeType,
            ],
        ];

        $resp = $client->post("/integration/sellers/{$sellerId}/seller-invoice-file", [
            'headers' => $headers,
            'multipart' => $multipart,
        ]);

        $body = (string) $resp->getBody();
        $decoded = json_decode($body, true);
        return is_array($decoded) ? $decoded : ['raw' => $body];
    } catch (\GuzzleHttp\Exception\RequestException $e) {
        $resp = $e->getResponse();
        $body = $resp ? (string) $resp->getBody() : '';
        $code = $resp ? $resp->getStatusCode() : 0;
        $plain = trim(mb_strtolower(strip_tags($body)));
        $error = trim($e->getMessage());
        if ($code) {
            $error = "HTTP {$code} - " . $error;
        }
        if ($body !== '') {
            // Detect Cloudflare block pages (common on stageapigw)
            $isCloudflare = str_contains($plain, 'cloudflare') || str_contains($plain, 'attention required') || str_contains($plain, 'sorry, you have been blocked') || str_contains($plain, 'please enable cookies');
            if ($code === 403 && $isCloudflare) {
                $host = parse_url($baseUrl, PHP_URL_HOST) ?: $baseUrl;
                $error = "HTTP 403 (Cloudflare blok) - {$host} isteği engelliyor. "
                    . "Bu genelde STAGE ortamında olur. Çözüm: PROD (`https://apigw.trendyol.com`) ile deneyin "
                    . "veya Trendyol’dan STAGE için IP allowlist/erişim talep edin.";
            } else {
                $error .= ' | body: ' . mb_substr(strip_tags($body), 0, 400);
            }
        }
        return null;
    } catch (Exception $e) {
        $error = $e->getMessage();
        return null;
    }
}

/**
 * Downloads GİB document ZIP (download endpoint) and saves it to disk.
 * Notes:
 * - Drafts require signed=false (Onaylanmadı).
 * - The download endpoint typically returns a ZIP.
 */
function downloadGibDocumentZip(
    Gib $gib,
    string $uuid,
    bool $signed,
    string $destZipPath,
    ?string &$error = null
): bool {
    // Defensive: 3 retry, ZIP magic byte check, session expire auto-relogin.
    // GIB session 10-15 indirme sonra "Oturum zamanaşımına uğradı" diyor — bu
    // durumda $gib->login() ile yeni token alip retry yapariz.
    $maxAttempts = 3;
    $lastErr = '';
    $reloginAttempted = false;

    for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
        try {
            $url = $gib->getDownloadURL($uuid, $signed);
            $options = [
                'http' => [
                    'user_agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
                    'timeout' => 30,
                    'ignore_errors' => true,
                ]
            ];
            $http_response_header = null;
            $data = @file_get_contents($url, false, stream_context_create($options));

            $httpStatus = 0;
            if (isset($http_response_header[0]) && preg_match('#HTTP/[\d.]+\s+(\d+)#', $http_response_header[0], $m)) {
                $httpStatus = (int) $m[1];
            }

            if ($data === false || $data === '') {
                $lastErr = "indirme boş (HTTP {$httpStatus})";
            } elseif (strncmp($data, 'PK', 2) === 0) {
                // ZIP geçerli — disk'e yaz, başarı
                $dir = dirname($destZipPath);
                if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
                    $error = 'Kayıt dizini oluşturulamadı: ' . $dir;
                    return false;
                }
                if (@file_put_contents($destZipPath, $data) === false) {
                    $error = 'Zip dosyası kaydedilemedi: ' . $destZipPath;
                    return false;
                }
                return true;
            } else {
                // ZIP magic yok — büyük ihtimal HTML/JSON hata response
                $headHex = bin2hex(substr($data, 0, 4));
                $bodyPeek = trim(substr(strip_tags($data), 0, 200));
                $lastErr = "ZIP magic yok (HTTP {$httpStatus}, " . strlen($data) . " byte, magic={$headHex})";
                if ($bodyPeek !== '') $lastErr .= " mesaj: " . $bodyPeek;

                // SESSION EXPIRED tespiti: GİB hata mesajları
                $isSessionExpired = (
                    stripos($bodyPeek, 'oturum') !== false ||
                    stripos($bodyPeek, 'token') !== false ||
                    stripos($bodyPeek, 'zamanaşım') !== false ||
                    stripos($bodyPeek, 'session') !== false ||
                    stripos($bodyPeek, 'expired') !== false
                );
                if ($isSessionExpired && !$reloginAttempted) {
                    $reloginAttempted = true;
                    try {
                        $gib->login(); // Yeniden login — token yenile
                        // Login OK, hemen retry (sleep yapmadan)
                        continue;
                    } catch (Throwable $loginErr) {
                        $lastErr .= " (re-login da fail: " . $loginErr->getMessage() . ")";
                    }
                }
            }

            // Diğer fail durumları — exponential backoff
            if ($attempt < $maxAttempts) {
                sleep($attempt * 2);
            }
        } catch (Exception $e) {
            $lastErr = $e->getMessage();
            if ($attempt < $maxAttempts) {
                sleep($attempt * 2);
            }
        }
    }
    $error = "Max retry ({$maxAttempts}) — son hata: {$lastErr}";
    return false;
}

/**
 * Try to find a headless browser executable (Chrome/Chromium/Edge) on Windows or Linux.
 */
function findHeadlessBrowserExe(): ?string
{
    $candidates = [
        // Windows Chrome / Edge
        'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe',
        'C:\\Program Files (x86)\\Google\\Chrome\\Application\\chrome.exe',
        'C:\\Program Files\\Microsoft\\Edge\\Application\\msedge.exe',
        'C:\\Program Files (x86)\\Microsoft\\Edge\\Application\\msedge.exe',
        // Linux Chrome / Chromium
        '/usr/bin/google-chrome-stable',
        '/usr/bin/google-chrome',
        '/usr/bin/chromium-browser',
        '/usr/bin/chromium',
        '/snap/bin/chromium',
        '/usr/local/bin/chromium',
    ];
    foreach ($candidates as $p) {
        if (is_file($p) && is_executable($p)) {
            return $p;
        }
    }
    return null;
}

/**
 * Python WSGI PDF service'e HTTP POST atar — wkhtmltopdf en iyi sonuç.
 * Sunucuda PHP exec/proc_open disabled olduğu için doğrudan binary çağıramıyoruz;
 * Python WSGI app aracılığıyla wkhtmltopdf çalışır (subprocess Python tarafında).
 *
 * Endpoint URL ve auth token config.local.php'de tanımlı:
 *   'pdf_service' => [
 *       'url' => 'https://earsiv.gemdtek.com/pdf-service/',
 *       'token' => 'long_random_secret',
 *   ]
 */
function renderHtmlWithPdfService(string $htmlPath, string $destPdfPath, ?string &$error = null): bool
{
    static $cfgCache = null;
    if ($cfgCache === null) {
        $cfgCache = ['url' => '', 'token' => ''];
        if (is_file(__DIR__ . '/config.local.php')) {
            $local = @include __DIR__ . '/config.local.php';
            if (is_array($local) && !empty($local['pdf_service']) && is_array($local['pdf_service'])) {
                $cfgCache['url'] = (string) ($local['pdf_service']['url'] ?? '');
                $cfgCache['token'] = (string) ($local['pdf_service']['token'] ?? '');
            }
        }
    }
    if ($cfgCache['url'] === '' || $cfgCache['token'] === '') {
        $error = 'pdf_service config eksik (config.local.php).';
        return false;
    }
    $html = @file_get_contents($htmlPath);
    if ($html === false || $html === '') {
        $error = 'HTML okunamadı: ' . $htmlPath;
        return false;
    }
    try {
        $client = new \GuzzleHttp\Client([
            'timeout' => 90,
            'connect_timeout' => 10,
            'http_errors' => false,
        ]);
        $response = $client->post($cfgCache['url'], [
            'body' => $html,
            'headers' => [
                'Content-Type' => 'text/html; charset=UTF-8',
                'X-Auth-Token' => $cfgCache['token'],
            ],
        ]);
        $status = $response->getStatusCode();
        if ($status !== 200) {
            $error = 'PDF service HTTP ' . $status . ': ' . substr((string) $response->getBody(), 0, 300);
            return false;
        }
        $pdfBytes = (string) $response->getBody();
        if ($pdfBytes === '' || strncmp($pdfBytes, '%PDF', 4) !== 0) {
            $error = 'PDF service geçersiz response (PDF magic yok).';
            return false;
        }
        $dir = dirname($destPdfPath);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            $error = 'Kayıt dizini oluşturulamadı: ' . $dir;
            return false;
        }
        if (@file_put_contents($destPdfPath, $pdfBytes) === false) {
            $error = 'PDF kaydedilemedi: ' . $destPdfPath;
            return false;
        }
        return true;
    } catch (Throwable $e) {
        $error = 'PDF service hatası: ' . $e->getMessage();
        return false;
    }
}

/**
 * wkhtmltopdf binary'sini bulur (kullanıcı home/bin dahil).
 */
function findWkhtmltopdfBin(): ?string
{
    $home = getenv('HOME') ?: ($_SERVER['HOME'] ?? null);
    $candidates = [];
    if ($home) {
        $candidates[] = rtrim($home, '/') . '/bin/wkhtmltopdf';
    }
    $candidates = array_merge($candidates, [
        '/home/USER/public_html/bin/wkhtmltopdf',
        '/usr/local/bin/wkhtmltopdf',
        '/usr/bin/wkhtmltopdf',
        '/opt/bin/wkhtmltopdf',
    ]);
    foreach ($candidates as $p) {
        if (is_file($p) && is_executable($p)) {
            return $p;
        }
    }
    return null;
}

/**
 * wkhtmltopdf ile HTML→PDF render. JavaScript desteği aktif (QR kod render edilir).
 * Auto-fit özelliği sayesinde A4'e tam sığar.
 */
function renderHtmlWithWkhtmltopdf(string $htmlPath, string $destPdfPath, ?string &$error = null): bool
{
    $bin = findWkhtmltopdfBin();
    if (!$bin) {
        $error = 'wkhtmltopdf binary bulunamadı.';
        return false;
    }
    if (!function_exists('shell_exec')) {
        $error = 'shell_exec disabled.';
        return false;
    }
    $dir = dirname($destPdfPath);
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        $error = 'Kayıt dizini oluşturulamadı: ' . $dir;
        return false;
    }
    // Önce var olan PDF'i sil ki "başarılı sayma" yanılgısına düşmeyelim
    if (is_file($destPdfPath)) {
        @unlink($destPdfPath);
    }
    $cmd = escapeshellarg($bin)
        . ' --enable-local-file-access'
        . ' --enable-javascript'
        . ' --javascript-delay 800'
        . ' --page-size A4'
        . ' --margin-top 5mm --margin-bottom 5mm --margin-left 5mm --margin-right 5mm'
        . ' --encoding UTF-8'
        . ' --quiet'
        . ' ' . escapeshellarg($htmlPath)
        . ' ' . escapeshellarg($destPdfPath)
        . ' 2>&1';
    $out = @shell_exec($cmd);
    if (is_file($destPdfPath) && filesize($destPdfPath) > 0) {
        return true;
    }
    $error = 'wkhtmltopdf hatası: ' . trim((string) $out);
    return false;
}

/**
 * mPDF tabanlı HTML→PDF render.
 * Shrink_tables_to_fit ile A4 portrait'e otomatik sığdırır.
 * Türkçe karakter için DejaVu Sans font'unu kullanır.
 */
function renderHtmlWithMpdf(string $htmlPath, string $destPdfPath, ?string &$error = null): bool
{
    if (!class_exists('\\Mpdf\\Mpdf')) {
        $error = 'mPDF yüklü değil (composer require mpdf/mpdf).';
        return false;
    }
    try {
        $html = @file_get_contents($htmlPath);
        if ($html === false || $html === '') {
            $error = 'HTML okunamadı: ' . $htmlPath;
            return false;
        }
        // Encoding normalize (UTF-8 zorla)
        $detected = mb_detect_encoding($html, ['UTF-8', 'ISO-8859-9', 'Windows-1254', 'ASCII'], true);
        if ($detected && $detected !== 'UTF-8') {
            $html = mb_convert_encoding($html, 'UTF-8', $detected);
        }
        // GİB HTML4 — JS bloklarını kaldır (mPDF JS çalıştırmaz, hata verir bazen)
        $html = preg_replace('#<script\b[^>]*>.*?</script>#is', '', $html);

        // posix_getuid() Windows'ta tanımsızdır → fatal. Uzantı yoksa güvenli fallback.
        $uid = function_exists('posix_getuid') ? posix_getuid() : (getmyuid() ?: 'app');
        $tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mpdf_' . $uid;
        if (!is_dir($tempDir)) {
            @mkdir($tempDir, 0775, true);
        }

        $mpdf = new \Mpdf\Mpdf([
            'mode' => 'utf-8',
            'format' => 'A4',
            'orientation' => 'P',
            'margin_left' => 5,
            'margin_right' => 5,
            'margin_top' => 5,
            'margin_bottom' => 5,
            'default_font' => 'dejavusans',
            'default_font_size' => 9,
            'shrink_tables_to_fit' => 1.4, // tablo A4'ü aşarsa %40'a kadar küçült
            'tempDir' => $tempDir,
        ]);
        $mpdf->showImageErrors = false;
        $mpdf->WriteHTML($html);
        $pdfBytes = $mpdf->Output('', 'S');

        $dir = dirname($destPdfPath);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            $error = 'Kayıt dizini oluşturulamadı: ' . $dir;
            return false;
        }
        if (@file_put_contents($destPdfPath, $pdfBytes) === false) {
            $error = 'PDF kaydedilemedi: ' . $destPdfPath;
            return false;
        }
        if (filesize($destPdfPath) <= 0) {
            $error = 'mPDF boş PDF üretti.';
            return false;
        }
        return true;
    } catch (Throwable $e) {
        $error = 'mPDF hatası: ' . $e->getMessage();
        return false;
    }
}

function toFileUrl(string $path): string
{
    $real = realpath($path) ?: $path;
    $real = str_replace('\\', '/', $real);
    // Ensure it starts with a slash for file:///C:/...
    if (preg_match('/^[A-Za-z]:\\//', $real)) {
        return 'file:///' . $real;
    }
    return 'file://' . $real;
}

/**
 * Render a local HTML file to PDF.
 *
 * Strategy:
 *   1. Headless Chrome/Chromium/Edge (if available, best quality)
 *   2. DomPDF fallback (pure PHP, works on Linux without binaries)
 */
function renderHtmlFileToPdf(string $htmlPath, string $destPdfPath, ?string &$error = null): bool
{
    $dir = dirname($destPdfPath);
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        $error = 'Kayıt dizini oluşturulamadı: ' . $dir;
        return false;
    }

    // -1) Python WSGI PDF service (wkhtmltopdf via HTTP) — best quality, sunucuda
    //     PHP'in exec/proc_open'u disabled olduğu için bu yol kullanılır.
    $svcErr = null;
    if (renderHtmlWithPdfService($htmlPath, $destPdfPath, $svcErr)) {
        return true;
    }

    // 0) wkhtmltopdf — PHP'den doğrudan exec (genelde disabled, fallback)
    $wkErr = null;
    if (renderHtmlWithWkhtmltopdf($htmlPath, $destPdfPath, $wkErr)) {
        return true;
    }

    // 1) Try headless browser first
    $exe = findHeadlessBrowserExe();
    if ($exe && function_exists('shell_exec')) {
        $pdfArg = $destPdfPath;
        if (DIRECTORY_SEPARATOR === '\\') {
            $pdfArg = str_replace('/', '\\', $destPdfPath);
        }
        $url = toFileUrl($htmlPath);
        $cmd = escapeshellarg($exe)
            . ' --headless'
            . ' --disable-gpu'
            . ' --no-first-run'
            . ' --no-default-browser-check'
            . ' --disable-extensions'
            . ' --no-sandbox'
            . ' --no-pdf-header-footer'
            . ' --print-to-pdf=' . escapeshellarg($pdfArg)
            . ' ' . escapeshellarg($url);
        @shell_exec($cmd . ' 2>&1');
        if (is_file($destPdfPath) && filesize($destPdfPath) > 0) {
            return true;
        }
    }

    // 2) mPDF — daha tolerant HTML4 parser, shrink_tables_to_fit ile A4'e otomatik sığdırır
    if (class_exists('\\Mpdf\\Mpdf')) {
        $mpdfErr = null;
        if (renderHtmlWithMpdf($htmlPath, $destPdfPath, $mpdfErr)) {
            return true;
        }
        // mPDF fail oldu, DomPDF'e geç (hatayı en sonda göstereceğiz)
    }

    // 3) DomPDF fallback (pure PHP)
    if (!class_exists('\\Dompdf\\Dompdf')) {
        $error = 'PDF dönüştürme: hiç bir engine bulunamadı (mPDF/DomPDF/Chrome).';
        return false;
    }
    try {
        $html = @file_get_contents($htmlPath);
        if ($html === false || $html === '') {
            $error = 'HTML dosyası okunamadı: ' . $htmlPath;
            return false;
        }

        // Encoding normalize (GİB bazen ISO-8859-9 / Windows-1254 gönderiyor)
        $detected = mb_detect_encoding($html, ['UTF-8', 'ISO-8859-9', 'Windows-1254', 'ASCII'], true);
        if ($detected && $detected !== 'UTF-8') {
            $html = mb_convert_encoding($html, 'UTF-8', $detected);
        }

        // GİB'in HTML'i sabit-genişlik tablolar (örn <table width="800">) kullanıyor.
        // CSS !important HTML attribute'larını DomPDF'te bazen yenmez — regex ile kaldıralım.
        // ÖNEMLİ: kapatma '>'sini KORUMAK için sadece "width=..." parçasını sil.
        $html = preg_replace('/(<table\b[^>]*?)\s+width\s*=\s*["\']?\d+%?["\']?/i', '$1', $html);
        $html = preg_replace('/(<td\b[^>]*?)\s+width\s*=\s*["\']?\d+%?["\']?/i', '$1', $html);

        // <meta charset> + Türkçe destekli font + agressif sığdırma CSS'i
        $inject = '<meta http-equiv="Content-Type" content="text/html; charset=UTF-8">'
                . '<meta charset="UTF-8">'
                . '<style>'
                . '@page { size: A4 portrait; margin: 6mm 5mm; }'
                . 'html, body { font-size: 8pt; margin: 0; padding: 0; max-width: 100%; }'
                . '* { max-width: 100% !important; box-sizing: border-box; }'
                . 'html, body, p, div, span, td, th, table, h1, h2, h3, h4, h5, h6, b, strong, i, em, label {'
                . '  font-family: "DejaVu Sans", sans-serif !important;'
                . '}'
                . 'table {'
                . '  width: 100% !important;'
                . '  max-width: 100% !important;'
                . '  table-layout: auto;'
                . '  border-collapse: collapse;'
                . '  font-size: 7pt;'
                . '}'
                . 'td, th {'
                . '  word-wrap: break-word;'
                . '  overflow-wrap: break-word;'
                . '  padding: 1pt 2pt;'
                . '  font-size: 7pt;'
                . '  vertical-align: top;'
                . '}'
                . 'img { max-width: 100%; height: auto; }'
                . 'h1 { font-size: 14pt; }'
                . 'h2 { font-size: 11pt; }'
                . 'h3, h4 { font-size: 10pt; }'
                . '</style>';
        if (stripos($html, '<head') !== false) {
            $html = preg_replace('/<head[^>]*>/i', '$0' . $inject, $html, 1);
        } elseif (stripos($html, '<html') !== false) {
            $html = preg_replace('/<html[^>]*>/i', '$0<head>' . $inject . '</head>', $html, 1);
        } else {
            $html = '<!DOCTYPE html><html><head>' . $inject . '</head><body>' . $html . '</body></html>';
        }

        $dompdf = new \Dompdf\Dompdf([
            // GİB HTML'i HTML4 Transitional DTD — html5 parser bazen "Parent table not found"
            // hatası veriyor; html4 (lenient) parser daha tolerant
            'isHtml5ParserEnabled' => false,
            'isRemoteEnabled' => false,
            'defaultFont' => 'DejaVu Sans',
            'isFontSubsettingEnabled' => true,
            // 96 (default) yerine 72 → tüm pt boyutları %75 olur, daha çok içerik sığar
            'dpi' => 72,
        ]);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();
        $pdfContent = $dompdf->output();
        if (@file_put_contents($destPdfPath, $pdfContent) === false) {
            $error = 'PDF kaydedilemedi: ' . $destPdfPath;
            return false;
        }
        if (filesize($destPdfPath) <= 0) {
            $error = 'DomPDF boş PDF üretti.';
            return false;
        }
        return true;
    } catch (Throwable $e) {
        $error = 'DomPDF hatası: ' . $e->getMessage();
        return false;
    }
}

function rmDirRecursive(string $dir): void
{
    if (!is_dir($dir)) return;
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $file) {
        /** @var SplFileInfo $file */
        if ($file->isDir()) {
            @rmdir($file->getPathname());
        } else {
            @unlink($file->getPathname());
        }
    }
    @rmdir($dir);
}

function findFirstFileWithExtension(string $rootDir, string $extLower): ?string
{
    if (!is_dir($rootDir)) return null;
    $extLower = ltrim(strtolower($extLower), '.');
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($rootDir, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($it as $file) {
        /** @var SplFileInfo $file */
        if ($file->isFile()) {
            $ext = strtolower(pathinfo($file->getFilename(), PATHINFO_EXTENSION));
            if ($ext === $extLower) {
                return $file->getPathname();
            }
        }
    }
    return null;
}

function windowsExpandArchive(string $zipPath, string $destDir, ?string &$error = null): bool
{
    // Requires PowerShell (available on Windows). Uses Expand-Archive.
    if (!is_file($zipPath)) {
        $error = 'Zip bulunamadı.';
        return false;
    }
    if (!is_dir($destDir) && !@mkdir($destDir, 0775, true) && !is_dir($destDir)) {
        $error = 'Geçici dizin oluşturulamadı: ' . $destDir;
        return false;
    }
    $zipPathEsc = str_replace("'", "''", $zipPath);
    $destDirEsc = str_replace("'", "''", $destDir);
    $ps = "Expand-Archive -Path '$zipPathEsc' -DestinationPath '$destDirEsc' -Force";
    $cmd = 'powershell -NoProfile -NonInteractive -ExecutionPolicy Bypass -Command ' . escapeshellarg($ps);
    $out = @shell_exec($cmd . ' 2>&1');
    // Expand-Archive is sometimes silent on success
    if (!is_dir($destDir) || (count(scandir($destDir) ?: []) <= 2)) {
        // If empty, treat as failure
        $error = 'Zip açılamadı (PowerShell Expand-Archive).'
            . ($out ? (' Çıktı: ' . trim($out)) : '');
        return false;
    }
    return true;
}

/**
 * Extract a PDF from ZIP if present. If not present but HTML exists, render HTML to PDF.
 * Writes ONLY the final PDF; does not keep XML. Optionally writes debug HTML when conversion fails.
 */
function extractPdfFromZip(string $zipPath, string $destPdfPath, ?string &$error = null): bool
{
    // Fallback: if ZipArchive extension is missing, use PowerShell Expand-Archive (Windows)
    if (!class_exists('ZipArchive')) {
        $tmpDir = rtrim((sys_get_temp_dir() ?: dirname($destPdfPath)), "\\/") . DIRECTORY_SEPARATOR
            . 'gibzip_' . md5($zipPath . $destPdfPath . microtime(true));
        $expErr = null;
        if (!windowsExpandArchive($zipPath, $tmpDir, $expErr)) {
            $error = 'ZipArchive eklentisi yok (PHP zip extension). Ayrıca PowerShell ile de açılamadı: ' . ($expErr ?: 'Bilinmeyen hata');
            rmDirRecursive($tmpDir);
            return false;
        }
        $pdfFile = findFirstFileWithExtension($tmpDir, 'pdf');
        if ($pdfFile) {
            $dir = dirname($destPdfPath);
            if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
                $error = 'Kayıt dizini oluşturulamadı: ' . $dir;
                rmDirRecursive($tmpDir);
                return false;
            }
            if (!@copy($pdfFile, $destPdfPath)) {
                $error = 'PDF kopyalanamadı.';
                rmDirRecursive($tmpDir);
                return false;
            }
            rmDirRecursive($tmpDir);
            return true;
        }
        $htmlFile = findFirstFileWithExtension($tmpDir, 'html') ?: findFirstFileWithExtension($tmpDir, 'htm');
        if ($htmlFile) {
            $ok = renderHtmlFileToPdf($htmlFile, $destPdfPath, $error);
            // Clean extracted files regardless
            rmDirRecursive($tmpDir);
            return $ok;
        }
        rmDirRecursive($tmpDir);
        $error = 'Zip içinde PDF/HTML bulunamadı.';
        return false;
    }
    $zip = new ZipArchive();
    if ($zip->open($zipPath) !== true) {
        $error = 'Zip açılamadı: ' . $zipPath;
        return false;
    }
    $pdfName = null;
    $htmlName = null;
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = (string) $zip->getNameIndex($i);
        // ignore directories
        if ($name === '' || str_ends_with($name, '/')) {
            continue;
        }
        if (preg_match('/\.pdf$/i', $name)) {
            $pdfName = $name;
            break;
        }
        if ($htmlName === null && preg_match('/\.(html?|xhtml)$/i', $name)) {
            $htmlName = $name;
        }
    }
    if ($pdfName !== null) {
        $contents = $zip->getFromName($pdfName);
        $zip->close();
        if ($contents === false || $contents === '') {
            $error = 'PDF okunamadı: ' . $pdfName;
            return false;
        }
        $dir = dirname($destPdfPath);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            $error = 'Kayıt dizini oluşturulamadı: ' . $dir;
            return false;
        }
        if (@file_put_contents($destPdfPath, $contents) === false) {
            $error = 'PDF kaydedilemedi: ' . $destPdfPath;
            return false;
        }
        return true;
    }

    if ($htmlName === null) {
        $zip->close();
        $error = 'Zip içinde PDF/HTML bulunamadı.';
        return false;
    }

    $html = $zip->getFromName($htmlName);
    $zip->close();
    if ($html === false || $html === '') {
        $error = 'HTML okunamadı: ' . $htmlName;
        return false;
    }

    $tmpDir = sys_get_temp_dir() ?: dirname($destPdfPath);
    $tmpHtml = rtrim($tmpDir, "\\/") . DIRECTORY_SEPARATOR . 'gib_' . md5($zipPath . $destPdfPath . microtime(true)) . '.html';
    if (@file_put_contents($tmpHtml, $html) === false) {
        $error = 'Geçici HTML yazılamadı.';
        return false;
    }

    $ok = renderHtmlFileToPdf($tmpHtml, $destPdfPath, $error);
    @unlink($tmpHtml);
    $debugHtml = preg_replace('/\.pdf$/i', '.html', $destPdfPath);
    if ($ok) {
        // Başarılı conversion: önceki başarısız denemeden kalan debug HTML varsa temizle
        if (is_file($debugHtml)) {
            @unlink($debugHtml);
        }
        return true;
    }
    // Başarısız: debug için HTML'i kaydet
    @file_put_contents($debugHtml, $html);
    return false;
}

$loginErrors = [];
$gibInvoice = null;

// GİB login'i yalnızca GİRİŞ YAPMIŞ web kullanıcıları için otomatik yapılır.
// Neden auth kontrolü: index.php'de bootstrap authGate'ten ÖNCE çalışıyor; login
// koşulu olmadan siteye gelen HER yetkisiz istek (bot, tarayıcı, uptime kontrolü)
// GİB'e bir login round-trip'i tetikliyordu — bu da GİB oturum throttle'ına ve
// "oturum zamanaşımı" hatalarına yol açıyordu. Session bootstrap'te başlatıldığından
// auth.php'yi require etmeden $_SESSION'a doğrudan bakılabilir.
// CLI (cron) tarafında hiç login yok: otomasyon kendi bağlantısını automationGetGib() ile kurar.
if (PHP_SAPI !== 'cli' && !empty($_SESSION['auth_user_id'])) {
    $gibInvoice = createGib(DocumentType::Invoice, $config, $loginErrors['invoice']);

    if (($loginErrors['invoice'] ?? '')) {
        $message = 'GİB bağlantısı kurulamadı. ' . implode(' | ', array_filter($loginErrors));
        $messageType = 'error';
    }
}
