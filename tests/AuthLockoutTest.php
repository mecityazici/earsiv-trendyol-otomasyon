<?php

declare(strict_types=1);

// bootstrap CLI'da cookie tabanlı session başlatmaya çalışıp "headers already sent"
// uyarısı üretiyor (PHPUnit banner'ından sonra). Cookie'siz session'ı önce başlatırsak
// bootstrap kendi bloğunu atlar ve uyarı çıkmaz.
if (session_status() !== PHP_SESSION_ACTIVE) {
    @ini_set('session.use_cookies', '0');
    @session_start();
}
if (!defined('AUTOMATION_SKIP_CLI_RUN')) {
    define('AUTOMATION_SKIP_CLI_RUN', true);
}
require_once __DIR__ . '/../app/bootstrap.php';
require_once __DIR__ . '/../app/auth.php';

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * auth.php brute-force kilit davranışı. Kilit süresi dolduğunda failed_attempts
 * sıfırlanmalı; önceden tek yanlış deneme (5->6) hesabı anında yeniden kilitliyordu.
 */
#[Group('integration')]
class AuthLockoutTest extends TestCase
{
    private ?PDO $admin = null;
    private ?PDO $pdo = null;
    private string $testDb = 'fatura_auth_phpunit_test';

    /**
     * DB config'i doğrudan kur — PHPUnit test dosyasını global olmayan kapsamda
     * yüklediğinden bootstrap'in $dbConfig global'i burada erişilebilir değil.
     */
    private function resolveDbConfig(): array
    {
        $cfg = ['driver' => 'mysql', 'host' => 'localhost', 'port' => 3306,
                'database' => 'trendyol_panel', 'username' => 'root', 'password' => ''];
        $localPath = __DIR__ . '/../app/config.local.php';
        if (is_file($localPath)) {
            $local = @include $localPath;
            if (is_array($local) && !empty($local['db']) && is_array($local['db'])) {
                $cfg = array_merge($cfg, $local['db']);
            }
        }
        return $cfg;
    }

    protected function setUp(): void
    {
        $dbConfig = $this->resolveDbConfig();
        try {
            $this->admin = new PDO(
                sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $dbConfig['host'], $dbConfig['port']),
                $dbConfig['username'],
                $dbConfig['password'],
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 3]
            );
        } catch (Throwable $e) {
            $this->markTestSkipped('MySQL erişilemiyor: ' . $e->getMessage());
        }

        $this->admin->exec("DROP DATABASE IF EXISTS `{$this->testDb}`");
        $this->admin->exec("CREATE DATABASE `{$this->testDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

        $testDbConfig = array_merge($dbConfig, ['database' => $this->testDb]);
        $err = null;
        $this->pdo = getTrendyolPdo($testDbConfig, $err);
        $this->assertNotNull($this->pdo, 'test DB bağlantısı: ' . (string) $err);

        authEnsureSchema($this->pdo);
        authCreateUser($this->pdo, 'admin', 'correct-horse-battery', $ce);
    }

    protected function tearDown(): void
    {
        if ($this->admin) {
            $this->admin->exec("DROP DATABASE IF EXISTS `{$this->testDb}`");
        }
    }

    private function failedAttempts(): int
    {
        return (int) $this->pdo
            ->query("SELECT failed_attempts FROM admin_users WHERE username='admin'")
            ->fetchColumn();
    }

    public function testFiveFailuresLockTheAccount(): void
    {
        for ($i = 0; $i < 5; $i++) {
            authAttemptLogin($this->pdo, 'admin', 'wrong', $lr);
        }
        $row = $this->pdo->query("SELECT failed_attempts, locked_until FROM admin_users WHERE username='admin'")
            ->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(5, (int) $row['failed_attempts'], '5 denemede sayaç 5');
        $this->assertNotEmpty($row['locked_until'], 'kilit uygulandı');

        // kilitliyken doğru parola bile reddedilir
        $this->assertFalse(
            authAttemptLogin($this->pdo, 'admin', 'correct-horse-battery', $lr),
            'kilitliyken doğru parola reddedildi'
        );
    }

    public function testExpiredLockResetsCounterAndDoesNotInstantlyRelock(): void
    {
        for ($i = 0; $i < 5; $i++) {
            authAttemptLogin($this->pdo, 'admin', 'wrong', $lr);
        }
        // kilit süresini geçmişe çek (kodun kullandığı PHP saat dilimiyle tutarlı)
        $past = (new DateTimeImmutable('-1 minute'))->format('Y-m-d H:i:s');
        $this->pdo->prepare("UPDATE admin_users SET locked_until = :p WHERE username='admin'")
            ->execute([':p' => $past]);

        // kilit dolduktan sonra TEK yanlış deneme ANINDA yeniden kilitlememeli
        authAttemptLogin($this->pdo, 'admin', 'wrong-again', $lr);
        $row = $this->pdo->query("SELECT failed_attempts, locked_until FROM admin_users WHERE username='admin'")
            ->fetch(PDO::FETCH_ASSOC);

        $this->assertSame(1, (int) $row['failed_attempts'], 'kilit sonrası sayaç 1 (5+1=6 değil)');
        $stillLocked = !empty($row['locked_until']) && strtotime((string) $row['locked_until']) > time();
        $this->assertFalse($stillLocked, 'kilit sonrası tek yanlış deneme yeniden kilitlemedi');

        // doğru parola artık çalışır
        $this->assertTrue(
            authAttemptLogin($this->pdo, 'admin', 'correct-horse-battery', $lr),
            'kilit sonrası doğru parola giriş yaptı'
        );
    }
}
