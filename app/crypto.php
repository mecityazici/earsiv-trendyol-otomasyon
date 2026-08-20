<?php
declare(strict_types=1);

const APP_CRYPTO_PREFIX = 'enc:v1:';
const APP_CRYPTO_CIPHER = 'aes-256-gcm';

function appLocalConfig(): array
{
    static $local = null;
    if ($local !== null) {
        return $local;
    }

    $path = __DIR__ . '/config.local.php';
    if (!is_file($path)) {
        $local = [];
        return $local;
    }

    $loaded = @include $path;
    $local = is_array($loaded) ? $loaded : [];
    return $local;
}

function appCryptoSecret(): string
{
    $envSecret = getenv('FATURA_APP_SECRET');
    if (is_string($envSecret) && trim($envSecret) !== '') {
        return trim($envSecret);
    }

    $local = appLocalConfig();
    return trim((string) ($local['app_secret'] ?? ''));
}

function appCryptoEnabled(): bool
{
    return appCryptoSecret() !== ''
        && function_exists('openssl_encrypt')
        && function_exists('openssl_decrypt')
        && in_array(APP_CRYPTO_CIPHER, openssl_get_cipher_methods(), true);
}

function appCryptoKey(): string
{
    return hash('sha256', appCryptoSecret(), true);
}

function appEncryptSecretValue(?string $value): string
{
    $plain = (string) $value;
    if ($plain === '' || str_starts_with($plain, APP_CRYPTO_PREFIX) || !appCryptoEnabled()) {
        return $plain;
    }

    try {
        $iv = random_bytes(12);
        $tag = '';
        $cipherText = openssl_encrypt(
            $plain,
            APP_CRYPTO_CIPHER,
            appCryptoKey(),
            OPENSSL_RAW_DATA,
            $iv,
            $tag
        );
    } catch (Throwable) {
        return $plain;
    }

    if ($cipherText === false || $tag === '') {
        return $plain;
    }

    return APP_CRYPTO_PREFIX . base64_encode($iv . $tag . $cipherText);
}

function appDecryptSecretValue(?string $value): string
{
    $stored = (string) $value;
    if ($stored === '' || !str_starts_with($stored, APP_CRYPTO_PREFIX)) {
        return $stored;
    }
    if (!appCryptoEnabled()) {
        // Değer şifreli ama sır yok (örn. env web'de tanımlı, cron ortamında değil):
        // sessizce şifreli metni döndürmek "sebepsiz çalışmıyor" tablosu yaratır — iz bırak.
        error_log('[fatura-app] appDecryptSecretValue: sifreli deger var ama app_secret/OpenSSL yok, cozulemedi.');
        return $stored;
    }

    $payload = base64_decode(substr($stored, strlen(APP_CRYPTO_PREFIX)), true);
    if ($payload === false || strlen($payload) <= 28) {
        return $stored;
    }

    $iv = substr($payload, 0, 12);
    $tag = substr($payload, 12, 16);
    $cipherText = substr($payload, 28);
    $plain = openssl_decrypt(
        $cipherText,
        APP_CRYPTO_CIPHER,
        appCryptoKey(),
        OPENSSL_RAW_DATA,
        $iv,
        $tag
    );

    if ($plain === false) {
        error_log('[fatura-app] appDecryptSecretValue: sifre cozme basarisiz (app_secret degismis olabilir).');
        return $stored;
    }
    return $plain;
}
