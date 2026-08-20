<?php

declare(strict_types=1);

// bootstrap CLI'da cookie tabanlı session açıp "headers already sent" uyarısı üretir;
// cookie'siz session'ı önce başlatınca bootstrap kendi bloğunu atlar.
if (session_status() !== PHP_SESSION_ACTIVE) {
    @ini_set('session.use_cookies', '0');
    @session_start();
}
if (!defined('AUTOMATION_SKIP_CLI_RUN')) {
    define('AUTOMATION_SKIP_CLI_RUN', true);
}
require_once __DIR__ . '/../app/bootstrap.php';
require_once __DIR__ . '/../app/automation/db.php';
require_once __DIR__ . '/../app/automation/telegram.php';
require_once __DIR__ . '/../app/automation/state_machine.php';
require_once __DIR__ . '/../cron/automation_poll_telegram.php'; // automationHandleTelegramUpdate

use Mlevent\Fatura\Exceptions\ApiException;
use Mlevent\Fatura\Exceptions\BadResponseException;
use Mlevent\Fatura\Gib;
use Mlevent\Fatura\Interfaces\ModelInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Sahte GİB: createDraft/startSms/completeSms/getDownloadURL override edilir.
 * completeSms davranışı test senaryosuna göre ayarlanabilir (yanlış kod / timeout).
 */
if (!class_exists('AutomationFlowTestFakeGib')) {
    class AutomationFlowTestFakeGib extends Gib
    {
        public int $smsFailuresRemaining = 0;
        public bool $smsTransportError = false;
        public string $fakeZipPath = '';
        public int $createDraftCalls = 0;
        public int $completeSmsCalls = 0;

        public function createDraft(ModelInterface|array $data): bool
        {
            $this->createDraftCalls++;
            return true;
        }

        public function startSmsVerification(): ?string
        {
            return 'FAKE-OID-123';
        }

        public function completeSmsVerification(string $code, string $oid, array $documents): bool
        {
            $this->completeSmsCalls++;
            if ($this->smsTransportError) {
                $this->smsTransportError = false;
                throw new BadResponseException('cURL error 28: operation timed out (fake)');
            }
            if ($this->smsFailuresRemaining > 0) {
                $this->smsFailuresRemaining--;
                throw new ApiException('SMS ile imzalama başarısız: kod hatalı (fake)');
            }
            return true;
        }

        public function getDownloadURL(string $uuid, bool $signed = true): string
        {
            return $this->fakeZipPath; // downloadGibDocumentZip düz dosya yolunu file_get_contents ile okur
        }
    }
}

/**
 * Otomasyon state machine uçtan uca entegrasyon testi.
 * Gerçek: MySQL (ayrı test DB), ZIP/PDF çıkarma, dosya sistemi, sahte Trendyol HTTP sunucusu.
 * Sahte: GİB (FakeGib), Telegram (boş token = no-op).
 */
#[Group('integration')]
class AutomationFlowTest extends TestCase
{
    private ?PDO $admin = null;
    private ?PDO $pdo = null;
    private array $testDb = [];
    private array $config = [];
    private array $autoCfg = [];
    private AutomationFlowTestFakeGib $fake;
    private $stubProc = null;
    private array $stubPipes = [];
    private string $fakeZipPath = '';
    private string $pdfDir = '';
    private string $testDbName = 'fatura_automation_phpunit_test';
    private int $stubPort = 8938;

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

        // 1) MySQL erişimi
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

        $this->admin->exec("DROP DATABASE IF EXISTS `{$this->testDbName}`");
        $this->admin->exec("CREATE DATABASE `{$this->testDbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $this->testDb = array_merge($dbConfig, ['database' => $this->testDbName]);

        $err = null;
        $this->pdo = getTrendyolPdo($this->testDb, $err);
        $this->assertNotNull($this->pdo, 'test DB bağlantısı: ' . (string) $err);
        automationEnsureSchema($this->pdo);

        // 2) Sahte ZIP (geçerli PDF içeren)
        $pdfBody = "%PDF-1.4\n1 0 obj << /Type /Catalog /Pages 2 0 R >> endobj\n"
            . "2 0 obj << /Type /Pages /Kids [3 0 R] /Count 1 >> endobj\n"
            . "3 0 obj << /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] >> endobj\n"
            . str_repeat("% phpunit padding satiri - fatura entegrasyon testi\n", 25)
            . "trailer << /Root 1 0 R >>\n%%EOF\n";
        $this->fakeZipPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'phpunit_fake_gib.zip';
        @unlink($this->fakeZipPath);
        $zip = new ZipArchive();
        $zip->open($this->fakeZipPath, ZipArchive::CREATE);
        $zip->addFromString('fatura.pdf', $pdfBody);
        $zip->close();

        // 3) FakeGib'i automationGetGib önbelleğine enjekte et
        $this->fake = new AutomationFlowTestFakeGib();
        $this->fake->fakeZipPath = $this->fakeZipPath;
        $cache = &automationGetGibCache();
        $cache['gib'] = $this->fake;
        $cache['error'] = null;

        // 4) Sahte Trendyol API sunucusu (php -S)
        $stubFile = __DIR__ . '/fixtures/trendyol_stub.php';
        $this->stubProc = @proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $this->stubPort, $stubFile],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $this->stubPipes
        );
        if (!is_resource($this->stubProc)) {
            $this->markTestSkipped('Sahte Trendyol sunucusu başlatılamadı (proc_open).');
        }
        // Sunucunun ayağa kalkmasını bekle
        $up = false;
        for ($i = 0; $i < 40; $i++) {
            $c = @fsockopen('127.0.0.1', $this->stubPort, $en, $es, 0.2);
            if ($c) { fclose($c); $up = true; break; }
            usleep(150000);
        }
        if (!$up) {
            $this->markTestSkipped('Sahte Trendyol sunucusu ' . $this->stubPort . ' portunda yanıt vermedi.');
        }

        // 5) config + autoCfg. GİB faked (automationGetGib önbelleğe enjekte edildi),
        // bu yüzden GİB kimlik alanları kullanılmaz; yalnız trendyol + mode gerekli.
        $this->config = [
            'mode' => 'test',
            'username' => '',
            'password' => '',
            'trendyol' => [
                'baseUrl' => 'http://127.0.0.1:' . $this->stubPort,
                'sellerId' => '999999',
                'apiKey' => 'itest-key',
                'apiSecret' => 'itest-secret',
                'userAgent' => 'phpunit',
            ],
        ];
        $this->autoCfg = [
            'enabled' => true,
            'bot_token' => '',        // Telegram no-op
            'chat_id' => '111222',
            'auto_approve_under_amount' => 0.0,
        ];

        $this->pdfDir = __DIR__ . '/../downloads/gib_pdfs';
        $this->cleanPdfs();
    }

    protected function tearDown(): void
    {
        if (is_resource($this->stubProc)) {
            foreach ($this->stubPipes as $p) {
                if (is_resource($p)) {
                    @fclose($p);
                }
            }
            @proc_terminate($this->stubProc);
            @proc_close($this->stubProc);
        }
        $this->cleanPdfs();
        @unlink($this->fakeZipPath);
        @unlink(__DIR__ . '/../app/storage/automation_error.log');
        // GİB önbelleğini sıfırla (diğer testlere sızmasın)
        $cache = &automationGetGibCache();
        $cache['gib'] = null;
        $cache['error'] = null;
        if ($this->admin) {
            $this->admin->exec("DROP DATABASE IF EXISTS `{$this->testDbName}`");
        }
    }

    private function cleanPdfs(): void
    {
        foreach (glob($this->pdfDir . '/9900000000*.*') ?: [] as $f) {
            @unlink($f);
        }
    }

    private function seedOrder(
        int $pkg,
        string $orderNo,
        float $total,
        bool $commercial = false,
        ?bool $eInvoiceAvailable = null
    ): int
    {
        $invoiceAddress = [
            'taxNumber' => $commercial ? '1234567890' : '11111111111',
            'firstName' => 'Test', 'lastName' => 'Müşteri',
            'fullAddress' => 'Test Mah. Deneme Sok. No:1',
            'city' => 'İstanbul', 'district' => 'Kadıköy', 'countryCode' => 'TR',
        ];
        if ($commercial) $invoiceAddress['company'] = 'Test Kurumsal A.S.';
        if ($eInvoiceAvailable !== null) {
            $invoiceAddress['eInvoiceAvailable'] = $eInvoiceAvailable;
        }
        $orderData = [
            'shipmentPackageId' => $pkg,
            'orderNumber' => $orderNo,
            'orderDate' => (int) (microtime(true) * 1000),
            'customerFirstName' => 'Test',
            'customerLastName' => 'Müşteri',
            'grossAmount' => $total,
            'currencyCode' => 'TRY',
            'commercial' => $commercial,
            'invoiceAddress' => $invoiceAddress,
            'shipmentAddress' => ['countryCode' => 'TR'],
            'lines' => [
                ['productName' => 'Deneme Ürün', 'quantity' => 1, 'vatRate' => 20, 'lineUnitPrice' => $total],
            ],
        ];
        return automationInsertOrder($this->pdo, [
            'trendyol_order_number' => $orderNo,
            'shipment_package_id' => $pkg,
            'customer_name' => 'Test Müşteri',
            'total_amount' => $total,
            'currency' => 'TRY',
            'order_data_json' => json_encode($orderData, JSON_UNESCAPED_UNICODE),
            'state' => 'pending_approval',
        ]);
    }

    private function makeBatch(array $orderIds): int
    {
        $batchId = automationCreateBatch($this->pdo, count($orderIds));
        $ph = implode(',', array_fill(0, count($orderIds), '?'));
        $this->pdo->prepare("UPDATE automation_orders SET batch_id = ? WHERE id IN ($ph)")
            ->execute(array_merge([$batchId], $orderIds));
        return $batchId;
    }

    private function batchState(int $id): string
    {
        return automationFindBatchById($this->pdo, $id)['state'] ?? '?';
    }

    private function orderState(int $id): string
    {
        return automationFindOrderById($this->pdo, $id)['state'] ?? '?';
    }

    public function testEndToEndAutomationFlow(): void
    {
        $cfg = $this->config;
        $auto = $this->autoCfg;

        // ---- A: Mutlu yol (2 sipariş, 1 yanlış kod + doğru kod) ----
        $o1 = $this->seedOrder(9900000000101, 'TEST-A1', 250.00);
        $o2 = $this->seedOrder(9900000000102, 'TEST-A2', 480.50);
        $bA = $this->makeBatch([$o1, $o2]);
        automationTransitionBatch($this->pdo, $bA, 'pending_approval', 'approved', 'itest');

        $this->assertTrue(automationProcessApprovedBatch($this->pdo, $this->testDb, $cfg, $auto, $bA));
        $this->assertSame('waiting_sms_code', $this->batchState($bA));
        $this->assertSame(2, $this->fake->createDraftCalls, 'iki sipariş için createDraft');
        $this->assertSame('FAKE-OID-123', automationFindBatchById($this->pdo, $bA)['sms_operation_id']);
        $this->assertSame('invoice_created', $this->orderState($o1));
        $this->assertSame('invoice_created', $this->orderState($o2));
        $this->assertNotEmpty(automationFindOrderById($this->pdo, $o1)['invoice_uuid'], 'uuid dolu');
        $q = getGibTrendyolQueueByPackageId($this->testDb, 9900000000101, $qe);
        $this->assertIsArray($q);
        $this->assertSame(0, (int) $q['signed'], 'kuyruk signed=0');

        // yanlış kod -> batch ölmemeli
        $this->fake->smsFailuresRemaining = 1;
        $this->assertFalse(automationProcessSmsCodeBatch($this->pdo, $this->testDb, $cfg, $auto, $bA, '111111'));
        $this->assertSame('waiting_sms_code', $this->batchState($bA), 'yanlış kod sonrası hâlâ waiting');
        $this->assertSame(1, (int) automationFindBatchById($this->pdo, $bA)['sms_attempts']);

        // doğru kod -> imza + teslimat
        $this->assertTrue(automationProcessSmsCodeBatch($this->pdo, $this->testDb, $cfg, $auto, $bA, '123456'));
        $this->assertSame('verified', $this->batchState($bA));
        $this->assertSame('verified', $this->orderState($o1));
        $this->assertSame('verified', $this->orderState($o2));
        $this->assertFileExists($this->pdfDir . '/9900000000101.pdf');
        $this->assertGreaterThan(100, filesize($this->pdfDir . '/9900000000101.pdf'));
        $q = getGibTrendyolQueueByPackageId($this->testDb, 9900000000101, $qe);
        $this->assertSame(1, (int) $q['signed'], 'kuyruk signed=1');
        $this->assertSame(2, (int) $this->pdo->query('SELECT COUNT(*) FROM trendyol_invoice_uploads')->fetchColumn());
        $rowA = automationFindBatchById($this->pdo, $bA);
        $this->assertSame(2, (int) $rowA['success_count']);
        $this->assertSame(0, (int) $rowA['failed_count']);

        // ---- A2: Kurumsal + e-Fatura işaretli sipariş işletme tercihiyle e-Arşiv ----
        $corporateOrder = $this->seedOrder(
            9900000000111,
            'TEST-A-CORP',
            130.00,
            commercial: true,
            eInvoiceAvailable: true
        );
        $corporateBatch = $this->makeBatch([$corporateOrder]);
        automationTransitionBatch(
            $this->pdo,
            $corporateBatch,
            'pending_approval',
            'approved',
            'itest'
        );
        $draftsBeforeCorporate = $this->fake->createDraftCalls;
        $this->assertTrue(automationProcessApprovedBatch(
            $this->pdo,
            $this->testDb,
            $cfg,
            $auto,
            $corporateBatch
        ));
        $this->assertSame(
            $draftsBeforeCorporate + 1,
            $this->fake->createDraftCalls,
            'kurumsal e-Fatura işaretli sipariş için e-Arşiv createDraft çağrıldı'
        );
        $this->assertSame('invoice_created', $this->orderState($corporateOrder));
        $this->assertTrue(automationProcessSmsCodeBatch(
            $this->pdo,
            $this->testDb,
            $cfg,
            $auto,
            $corporateBatch,
            '123456'
        ));
        $this->assertSame('verified', $this->orderState($corporateOrder));

        // ---- B: Transport hatası (timeout) "yanlış kod" sayılmamalı ----
        $o3 = $this->seedOrder(9900000000103, 'TEST-B1', 99.90);
        $bB = $this->makeBatch([$o3]);
        automationTransitionBatch($this->pdo, $bB, 'pending_approval', 'approved', 'itest');
        automationProcessApprovedBatch($this->pdo, $this->testDb, $cfg, $auto, $bB);
        $this->fake->smsTransportError = true;
        $this->assertFalse(automationProcessSmsCodeBatch($this->pdo, $this->testDb, $cfg, $auto, $bB, '123456'));
        $this->assertSame('waiting_sms_code', $this->batchState($bB), 'timeout sonrası hâlâ waiting');
        $lg = $this->pdo->prepare("SELECT message FROM automation_log WHERE batch_id = :b ORDER BY id DESC LIMIT 1");
        $lg->execute([':b' => $bB]);
        $this->assertStringContainsString('bağlantı hatası', (string) $lg->fetchColumn());
        $this->assertTrue(automationProcessSmsCodeBatch($this->pdo, $this->testDb, $cfg, $auto, $bB, '123456'));
        $this->assertSame('verified', $this->batchState($bB));

        // ---- C: 3 yanlış deneme -> failed ----
        $o4 = $this->seedOrder(9900000000104, 'TEST-C1', 10.00);
        $bC = $this->makeBatch([$o4]);
        automationTransitionBatch($this->pdo, $bC, 'pending_approval', 'approved', 'itest');
        automationProcessApprovedBatch($this->pdo, $this->testDb, $cfg, $auto, $bC);
        $this->fake->smsFailuresRemaining = 99;
        automationProcessSmsCodeBatch($this->pdo, $this->testDb, $cfg, $auto, $bC, '000001');
        $this->assertSame('waiting_sms_code', $this->batchState($bC), 'deneme 1 hâlâ waiting');
        automationProcessSmsCodeBatch($this->pdo, $this->testDb, $cfg, $auto, $bC, '000002');
        $this->assertSame('waiting_sms_code', $this->batchState($bC), 'deneme 2 hâlâ waiting');
        automationProcessSmsCodeBatch($this->pdo, $this->testDb, $cfg, $auto, $bC, '000003');
        $this->assertSame('failed', $this->batchState($bC), 'deneme 3 failed');
        $this->fake->smsFailuresRemaining = 0;

        // ---- D: Sıkışan batch kurtarma ----
        $mk = function (string $state, int $minAgo): int {
            $id = automationCreateBatch($this->pdo, 1);
            $ts = (new DateTimeImmutable("-{$minAgo} minutes"))->format('Y-m-d H:i:s');
            $this->pdo->prepare('UPDATE automation_batches SET state = :s, updated_at = :u WHERE id = :i')
                ->execute([':s' => $state, ':u' => $ts, ':i' => $id]);
            return $id;
        };
        $dStuck = $mk('delivering', 20);
        $dFresh = $mk('creating_invoices', 5);
        $dSmsOld = $mk('waiting_sms_code', 70);
        $dSmsNew = $mk('waiting_sms_code', 30);
        automationRecoverStuckBatches($this->pdo, $auto);
        $this->assertSame('failed', $this->batchState($dStuck), 'delivering@20dk -> failed');
        $this->assertSame('creating_invoices', $this->batchState($dFresh), 'creating@5dk dokunulmadı');
        $this->assertSame('failed', $this->batchState($dSmsOld), 'waiting_sms@70dk -> failed');
        $this->assertSame('waiting_sms_code', $this->batchState($dSmsNew), 'waiting_sms@30dk dokunulmadı');

        // ---- E: Telegram update handler ----
        $authTg = array_merge($auto, ['chat_id' => '111222']);
        $this->assertFalse(automationHandleTelegramUpdate($this->pdo, $this->testDb, $cfg, $authTg, [
            'callback_query' => ['id' => '1', 'data' => 'batch_approve:1', 'message' => ['chat' => ['id' => 999], 'message_id' => 5]],
        ]), 'yetkisiz chat reddedildi');
        // Yetkisiz sohbetten kod benzeri metin: işlenmez (false) ama artık sessiz de
        // kalınmaz — bot chat-id'yi söyleyen bir yanıt dener (token boşken no-op).
        $this->assertFalse(automationHandleTelegramUpdate($this->pdo, $this->testDb, $cfg, $authTg, [
            'message' => ['chat' => ['id' => 999], 'text' => 'ABC123'],
        ]), 'yetkisiz sohbetten kod işlenmedi');

        $att0 = (int) automationFindBatchById($this->pdo, $dSmsNew)['sms_attempts'];
        $this->assertFalse(automationHandleTelegramUpdate($this->pdo, $this->testDb, $cfg, $authTg, [
            'message' => ['chat' => ['id' => 111222], 'text' => 'tamam'],
        ]), '"tamam" kod sanılmadı');
        $att1 = (int) automationFindBatchById($this->pdo, $dSmsNew)['sms_attempts'];
        $this->assertSame($att0, $att1, 'deneme harcanmadı');

        $o5 = $this->seedOrder(9900000000105, 'TEST-E1', 55.00);
        $bE = $this->makeBatch([$o5]);
        $this->assertTrue(automationHandleTelegramUpdate($this->pdo, $this->testDb, $cfg, $authTg, [
            'callback_query' => ['id' => '2', 'data' => "batch_approve:{$bE}", 'message' => ['chat' => ['id' => 111222], 'message_id' => 6]],
        ]), 'approve callback');
        $this->assertSame('waiting_sms_code', $this->batchState($bE));
        // Gerçek GİB kodu ALFANÜMERİK'tir (ör. "DMP2BG"). Handler bunu kod olarak
        // tanıyıp imzalamalı — regex \d{6}'ya daraltılınca harfli kodlar sessizce
        // reddediliyor, imzalama hiç ilerlemiyordu (kullanıcının bildirdiği hata).
        $this->assertTrue(automationHandleTelegramUpdate($this->pdo, $this->testDb, $cfg, $authTg, [
            'message' => ['chat' => ['id' => 111222], 'text' => 'DMP2BG'],
        ]), 'alfanümerik kod işlendi');
        $this->assertSame('verified', $this->batchState($bE), 'alfanümerik kod ile batch imzalandı');
        $this->assertFalse(automationHandleTelegramUpdate($this->pdo, $this->testDb, $cfg, $authTg, [
            'callback_query' => ['id' => '3', 'data' => "batch_approve:{$bE}", 'message' => ['chat' => ['id' => 111222], 'message_id' => 6]],
        ]), 'mükerrer approve işlenmedi');
        $this->assertTrue(automationHandleTelegramUpdate($this->pdo, $this->testDb, $cfg, $authTg, [
            'message' => ['chat' => ['id' => 111222], 'text' => '/status'],
        ]), '/status işlendi');

        // ---- F: çökme logu ----
        $logFile = __DIR__ . '/../app/storage/automation_error.log';
        @unlink($logFile);
        automationLogCrash($this->testDb, 'phpunit_context', new RuntimeException('phpunit kasıtlı hata'));
        $this->assertFileExists($logFile);
        $this->assertStringContainsString('phpunit kasıtlı hata', (string) file_get_contents($logFile));
        $cnt = (int) $this->pdo->query("SELECT COUNT(*) FROM automation_log WHERE level='error' AND message LIKE '%phpunit kasıtlı hata%'")->fetchColumn();
        $this->assertGreaterThanOrEqual(1, $cnt, 'çökme automation_log tablosuna yazıldı');

        // ---- G: iptal edilen (rejected) sipariş faturalanmamalı ----
        $o6 = $this->seedOrder(9900000000106, 'TEST-G1', 120.00);
        $o7 = $this->seedOrder(9900000000107, 'TEST-G2', 80.00);
        $bG = $this->makeBatch([$o6, $o7]);
        automationTransitionOrder($this->pdo, $o6, 'pending_approval', 'rejected', 'itest: kullanıcı iptali');
        automationTransitionBatch($this->pdo, $bG, 'pending_approval', 'approved', 'itest');
        $draftsBefore = $this->fake->createDraftCalls;
        $this->assertTrue(automationProcessApprovedBatch($this->pdo, $this->testDb, $cfg, $auto, $bG));
        $this->assertSame($draftsBefore + 1, $this->fake->createDraftCalls, 'yalnız 1 taslak kesildi');
        $this->assertSame('rejected', $this->orderState($o6), 'iptal edilen REJECTED kaldı');
        $this->assertSame('invoice_created', $this->orderState($o7));
        $this->assertNull(getGibTrendyolQueueByPackageId($this->testDb, 9900000000106, $qe), 'iptal için kuyruk yok');

        // ---- H: tümü iptal edilmiş batch -> failed (taslak kesilmeden) ----
        $o8 = $this->seedOrder(9900000000108, 'TEST-H1', 40.00);
        $bH = $this->makeBatch([$o8]);
        automationTransitionOrder($this->pdo, $o8, 'pending_approval', 'rejected', 'itest');
        automationTransitionBatch($this->pdo, $bH, 'pending_approval', 'approved', 'itest');
        $draftsBefore = $this->fake->createDraftCalls;
        $this->assertFalse(automationProcessApprovedBatch($this->pdo, $this->testDb, $cfg, $auto, $bH));
        $this->assertSame('failed', $this->batchState($bH));
        $this->assertSame($draftsBefore, $this->fake->createDraftCalls, 'hiç taslak kesilmedi');
        $lg = $this->pdo->prepare("SELECT message FROM automation_log WHERE batch_id = :b AND to_state='failed' ORDER BY id DESC LIMIT 1");
        $lg->execute([':b' => $bH]);
        $this->assertStringContainsString('İşlenecek sipariş kalmadı', (string) $lg->fetchColumn());

        // ---- I: tek sipariş teslimatı (retry'ın imzalı yolu) ----
        $o9 = $this->seedOrder(9900000000109, 'TEST-I1', 75.00);
        $uuid9 = 'itest-uuid-000109';
        automationUpdateOrder($this->pdo, $o9, ['invoice_uuid' => $uuid9, 'error_message' => 'önceki teslimat hatası']);
        automationTransitionOrder($this->pdo, $o9, 'pending_approval', 'failed', 'itest: teslimatta çökmüştü');
        upsertGibTrendyolInvoiceQueue($this->testDb, [
            'uuid' => $uuid9, 'shipment_package_id' => 9900000000109, 'order_number' => 'TEST-I1',
            'line_count' => 1, 'created_at' => (new DateTimeImmutable())->format('Y-m-d H:i:s'),
            'downloaded_at' => null, 'pdf_path' => null, 'signed' => 1, 'last_error' => null,
        ], $qe);
        $order9 = automationFindOrderById($this->pdo, $o9);
        automationDeliverOrder($this->pdo, $this->testDb, $cfg, $this->fake, $order9);
        $this->assertSame('verified', $this->orderState($o9), 'failed sipariş retry teslimatıyla verified');
        $this->assertFileExists($this->pdfDir . '/9900000000109.pdf');

        deleteGibTrendyolQueueRow($this->testDb, $uuid9, $de);
        $archivedQueue = getGibTrendyolQueueByPackageId($this->testDb, 9900000000109, $qe);
        $this->assertIsArray($archivedQueue, 'sunumdan arsivlense de idempotency kaydi korunur');
        $this->assertSame($uuid9, (string) ($archivedQueue['uuid'] ?? ''));

        // ---- J: SMS yeniden başlatma (kod süresi geçmiş / failed batch) ----
        // Senaryo: SMS gelir ama kullanıcı kodu giremez, 60 dk sonra recovery batch'i
        // failed'a çeker; taslaklar GİB'de imzasız kalır. "Yeni SMS iste" mevcut
        // taslakları yeniden kullanıp batch'i tekrar imzalanabilir yapmalı.
        $o10 = $this->seedOrder(9900000000110, 'TEST-J1', 60.00);
        $bJ = $this->makeBatch([$o10]);
        automationTransitionBatch($this->pdo, $bJ, 'pending_approval', 'approved', 'itest');
        automationProcessApprovedBatch($this->pdo, $this->testDb, $cfg, $auto, $bJ);
        $this->assertSame('waiting_sms_code', $this->batchState($bJ));
        // recovery'nin yapacağı gibi failed'a düşür (kod girilmedi senaryosu)
        automationTransitionBatch($this->pdo, $bJ, 'waiting_sms_code', 'failed', 'itest: kod süresi doldu');
        // taslak sayısı hâlâ 1 (order invoice_created + uuid dolu)
        $rsErr = null;
        $this->assertTrue(
            automationRestartSmsForBatch($this->pdo, $this->testDb, $cfg, $auto, $bJ, $rsErr),
            'restart başarılı olmalı: ' . (string) $rsErr
        );
        $rowJ = automationFindBatchById($this->pdo, $bJ);
        $this->assertSame('waiting_sms_code', $rowJ['state'], 'batch tekrar SMS bekliyor');
        $this->assertSame(0, (int) $rowJ['sms_attempts'], 'deneme sayacı sıfırlandı');
        $this->assertSame('FAKE-OID-123', $rowJ['sms_operation_id'], 'yeni OID kaydedildi');
        // yeni (alfanümerik) kodla imzala — taslak yeniden kullanıldı, kopya yok
        $draftsBefore = $this->fake->createDraftCalls;
        $this->assertTrue(automationProcessSmsCodeBatch($this->pdo, $this->testDb, $cfg, $auto, $bJ, 'ABC123'));
        $this->assertSame('verified', $this->batchState($bJ), 'restart sonrası imzalandı');
        $this->assertSame($draftsBefore, $this->fake->createDraftCalls, 'yeni taslak KESİLMEDİ (mevcut kullanıldı)');
        // taslaksız batch'te restart reddedilmeli
        $rsErr = null;
        $this->assertFalse(
            automationRestartSmsForBatch($this->pdo, $this->testDb, $cfg, $auto, $bJ, $rsErr),
            'verified batch için restart reddedilir'
        );
    }
}
