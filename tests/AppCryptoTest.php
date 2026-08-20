<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../app/crypto.php';

class AppCryptoTest extends TestCase
{
    private string|false $previousSecret;

    protected function setUp(): void
    {
        $this->previousSecret = getenv('FATURA_APP_SECRET');
    }

    protected function tearDown(): void
    {
        if ($this->previousSecret === false) {
            putenv('FATURA_APP_SECRET');
            return;
        }

        putenv('FATURA_APP_SECRET=' . $this->previousSecret);
    }

    public function testSecretValueStaysPlainWithoutConfiguredSecret(): void
    {
        putenv('FATURA_APP_SECRET');
        if (appCryptoSecret() !== '') {
            $this->markTestSkipped('Local app_secret is configured.');
        }

        $this->assertSame('plain-secret', appEncryptSecretValue('plain-secret'));
        $this->assertSame('plain-secret', appDecryptSecretValue('plain-secret'));
    }

    public function testSecretValueEncryptsAndDecryptsWhenSecretIsConfigured(): void
    {
        putenv('FATURA_APP_SECRET=test-secret-for-unit-tests-0000000000000000');

        $encrypted = appEncryptSecretValue('plain-secret');

        $this->assertStringStartsWith(APP_CRYPTO_PREFIX, $encrypted);
        $this->assertNotSame('plain-secret', $encrypted);
        $this->assertSame('plain-secret', appDecryptSecretValue($encrypted));
    }
}
