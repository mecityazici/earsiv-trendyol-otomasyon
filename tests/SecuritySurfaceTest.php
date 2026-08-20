<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../app/security.php';

class SecuritySurfaceTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__);
    }

    public function testSensitiveRuntimeArtifactsAreIgnored(): void
    {
        $ignore = (string) file_get_contents($this->root . '/.gitignore');

        $this->assertStringContainsString('/downloads/', $ignore);
        $this->assertStringContainsString('app/config.local.php', $ignore);
        $this->assertStringContainsString('*.sql', $ignore);
        $this->assertStringContainsString('*.sqlite', $ignore);
        $this->assertStringContainsString('debug_*.php', $ignore);
    }

    public function testApacheRulesDenyAllSensitiveSurfaces(): void
    {
        $rules = (string) file_get_contents($this->root . '/.htaccess');

        foreach (['app|bin|config|cron', 'downloads', 'debug_', 'sql', 'sqlite', '-Indexes', '-MultiViews'] as $marker) {
            $this->assertStringContainsString($marker, $rules);
        }
        $this->assertStringContainsString('(?!well-known', $rules);
    }

    public function testNonApacheSecurityRulesAreShipped(): void
    {
        $iis = (string) file_get_contents($this->root . '/web.config');
        $nginx = (string) file_get_contents($this->root . '/config/nginx-security.conf.example');

        foreach (['app', 'downloads', 'sql', 'debug_'] as $marker) {
            $this->assertStringContainsString($marker, $iis);
            $this->assertStringContainsString($marker, $nginx);
        }
        // IIS bunları üst seviye requestFiltering koleksiyonunda zaten tanımlar;
        // yeniden eklemek duplicate-key kaynaklı HTTP 500.19 üretir.
        $this->assertStringNotContainsString('<add segment="bin"', $iis);
        $this->assertStringNotContainsString('<add fileExtension=".config"', $iis);
    }

    public function testArtifactScannerReportsKindsWithoutReadingContents(): void
    {
        $temp = sys_get_temp_dir() . '/fatura-security-' . bin2hex(random_bytes(6));
        mkdir($temp . '/downloads', 0700, true);
        file_put_contents($temp . '/private.sql', 'credential-value-that-must-not-be-read');
        file_put_contents($temp . '/debug_probe.php', '<?php // credential-value-that-must-not-be-read');
        file_put_contents($temp . '/downloads/invoice.pdf', 'customer-value-that-must-not-be-read');

        try {
            $summary = appSecuritySensitiveArtifactSummary($temp);
            $encoded = json_encode($summary);

            $this->assertSame(3, $summary['total']);
            $this->assertSame(1, $summary['categories']['database_dump']);
            $this->assertSame(1, $summary['categories']['debug_script']);
            $this->assertSame(1, $summary['categories']['runtime_document']);
            $this->assertStringNotContainsString('credential-value', (string) $encoded);
            $this->assertStringNotContainsString('customer-value', (string) $encoded);

            $findings = json_encode(appSecurityDoctor(
                $temp,
                ['debug' => true, 'password' => 'local-config-value-that-must-not-leak'],
                'application-secret-value-that-must-not-leak'
            ));
            $this->assertStringNotContainsString('local-config-value', (string) $findings);
            $this->assertStringNotContainsString('application-secret-value', (string) $findings);
        } finally {
            @unlink($temp . '/downloads/invoice.pdf');
            @rmdir($temp . '/downloads');
            @unlink($temp . '/private.sql');
            @unlink($temp . '/debug_probe.php');
            @rmdir($temp);
        }
    }

    public function testDocumentationDoesNotContainTokenShapedSetTokenExample(): void
    {
        $readme = (string) file_get_contents($this->root . '/README.md');

        $this->assertDoesNotMatchRegularExpression("/setToken\\('[a-f0-9]{64,}'\\)/i", $readme);
    }

    public function testPanelAndDeployResponsesAreNotCacheable(): void
    {
        $index = (string) file_get_contents($this->root . '/index.php');
        $deploy = (string) file_get_contents($this->root . '/deploy.php');

        $this->assertStringContainsString('Cache-Control: no-store', $index);
        $this->assertStringContainsString("\$page = 'automation_dashboard'", $index);
        $this->assertStringContainsString('Cache-Control: no-store', $deploy);
        $this->assertStringNotContainsString("'output' => \$output", $deploy);
    }

    public function testFiscalCleanupArchivesInsteadOfErasingIdempotencyEvidence(): void
    {
        $bootstrap = (string) file_get_contents($this->root . '/app/bootstrap.php');
        $actions = (string) file_get_contents($this->root . '/app/actions.php');
        $dashboard = (string) file_get_contents($this->root . '/pages/automation_dashboard.php');

        $this->assertStringContainsString('archived TINYINT(1) NOT NULL DEFAULT 0', $bootstrap);
        $this->assertStringContainsString('SET archived = 1', $bootstrap);
        $this->assertStringContainsString("\$status === 'creating'", $bootstrap);
        $this->assertStringContainsString("['failed', 'creation_unknown']", $bootstrap);
        $this->assertStringContainsString('delete_package_links', $actions);
        $this->assertStringContainsString('delete_manual_links', $actions);
        $this->assertStringContainsString('assertGibTrendyolDraftDeletionSafe', $actions);
        $this->assertStringContainsString('assertGibManualDraftDeletionSafe', $actions);
        $this->assertStringContainsString('gib_manual_invoice_claims', $bootstrap);
        $this->assertStringContainsString('WHERE account_key = ?', $bootstrap);
        $this->assertStringContainsString('$deleteManualAccountKey', $actions);
        $this->assertStringContainsString('findCompletedGibManualInvoiceClaim', $actions);
        $this->assertStringContainsString('$manualSessionResumed', $actions);
        $this->assertStringContainsString('$durableReleased', $actions);
        $this->assertStringNotContainsString('DELETE FROM gib_trendyol_invoice_queue', $actions);
        $this->assertStringContainsString("state NOT IN ('verified', 'rejected', 'failed', 'postponed', 'needs_review')", $actions);
        $this->assertStringContainsString("\$order['state'] !== 'pending_approval'", $actions);
        $this->assertStringContainsString('İnceleme kuyruğundaki sipariş otomatik kesime alınmaz', $actions);
        $poll = (string) file_get_contents($this->root . '/cron/automation_poll_orders.php');
        $this->assertStringContainsString('automationClassifyOrderQueue', $poll);
        $this->assertStringContainsString("'needs_review'", $poll);
        $nav = (string) file_get_contents($this->root . '/views/partials/nav.php');
        $this->assertStringContainsString("'automation_dashboard' => 'Otomasyon'", $nav);
        $this->assertStringNotContainsString("'document_detail'", $nav);
        $this->assertStringNotContainsString("'delete_document'", $nav);
        $this->assertStringContainsString('İdempotency kanıtları korunur', $dashboard);
    }
}
