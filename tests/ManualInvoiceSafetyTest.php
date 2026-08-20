<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

require_once __DIR__ . '/../app/manual_invoice.php';

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ManualInvoiceSafetyTest extends TestCase
{
    private const ACCOUNT_A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const ACCOUNT_B = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    protected function setUp(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            @ini_set('session.use_cookies', '0');
            @ini_set('session.cache_limiter', '');
            if (session_id() === '') {
                session_id('manual-invoice-safety-' . getmypid());
            }
            $this->assertTrue(@session_start(), 'CLI test session must start');
        }
        unset($_SESSION['manual_invoice_requests']);
    }

    public function testCorporateRecipientAlwaysUsesEArchive(): void
    {
        $route = manualTrendyolInvoiceRoute([
            'commercial' => true,
            'invoiceAddress' => ['eInvoiceAvailable' => true],
        ]);
        $this->assertSame('e_archive', $route['route']);

        $missingMarker = manualTrendyolInvoiceRoute([
            'commercial' => true,
            'invoiceAddress' => [],
        ]);
        $invalidMarker = manualTrendyolInvoiceRoute([
            'commercial' => 'true',
            'invoiceAddress' => ['eInvoiceAvailable' => 'unknown'],
        ]);
        $legacyCorporate = manualTrendyolInvoiceRoute([
            'invoiceAddress' => ['company' => 'Ornek A.S.', 'taxNumber' => '1234567890'],
        ]);
        $legacyOrderVkn = manualTrendyolInvoiceRoute([
            'taxNumber' => '1234567890',
            'invoiceAddress' => ['eInvoiceAvailable' => true],
        ]);

        $this->assertSame('e_archive', $missingMarker['route']);
        $this->assertSame('e_archive', $invalidMarker['route']);
        $this->assertSame('e_archive', $legacyCorporate['route']);
        $this->assertSame('e_archive', $legacyOrderVkn['route']);
    }

    public function testIndividualEInvoiceMarkerKeepsExistingRoute(): void
    {
        $stringRoute = manualTrendyolInvoiceRoute([
            'commercial' => false,
            'invoiceAddress' => ['eInvoiceAvailable' => '1'],
        ]);
        $legacyTcknRoute = manualTrendyolInvoiceRoute([
            'invoiceAddress' => [
                'taxNumber' => '11111111111',
                'eInvoiceAvailable' => true,
            ],
        ]);
        $this->assertSame('e_invoice', $stringRoute['route']);
        $this->assertSame('e_invoice', $legacyTcknRoute['route']);
    }

    public function testInvalidIndividualMarkerRequiresManualReview(): void
    {
        $invalidIndividualMarker = manualTrendyolInvoiceRoute([
            'commercial' => false,
            'invoiceAddress' => ['eInvoiceAvailable' => 'unknown'],
        ]);
        $nullIndividualMarker = manualTrendyolInvoiceRoute([
            'commercial' => false,
            'invoiceAddress' => ['eInvoiceAvailable' => null],
        ]);
        $this->assertSame('manual_review', $invalidIndividualMarker['route']);
        $this->assertSame('manual_review', $nullIndividualMarker['route']);
    }

    public function testExplicitNonEInvoiceAndLegacyIndividualOrdersUseEArchive(): void
    {
        $explicit = manualTrendyolInvoiceRoute([
            'commercial' => true,
            'invoiceAddress' => ['eInvoiceAvailable' => false],
        ]);
        $legacy = manualTrendyolInvoiceRoute(['commercial' => false]);

        $this->assertSame('e_archive', $explicit['route']);
        $this->assertSame('e_archive', $legacy['route']);
    }

    public function testAmountReconciliationUsesBoundedTwoCentTolerance(): void
    {
        $this->assertTrue(manualInvoiceAmountsMatch(100.00, 100.02));
        $this->assertTrue(manualInvoiceAmountsMatch(100.00, 99.98));
        $this->assertFalse(manualInvoiceAmountsMatch(100.00, 100.03));
        $this->assertFalse(manualInvoiceAmountsMatch(0.00, 0.00));
        $this->assertFalse(manualInvoiceAmountsMatch(100.00, NAN));
    }

    public function testCompletedManualRequestTokenReturnsOriginalUuidWithoutReclaim(): void
    {
        $token = manualInvoiceIssueRequestToken(self::ACCOUNT_A);
        $first = manualInvoiceClaimRequestToken($token, '', self::ACCOUNT_A);
        $this->assertSame('claimed', $first['status']);
        $this->assertSame(
            PHP_SESSION_NONE,
            session_status(),
            'processing claim must be flushed before the external GIB request'
        );

        manualInvoiceCompleteRequestToken(
            $token,
            '33333333-3333-4333-8333-333333333333',
            self::ACCOUNT_A
        );
        $duplicate = manualInvoiceClaimRequestToken($token, '', self::ACCOUNT_A);

        $this->assertSame('completed', $duplicate['status']);
        $this->assertSame('33333333-3333-4333-8333-333333333333', $duplicate['uuid']);
    }

    public function testCompletedManualTokenRejectsDifferentPayload(): void
    {
        $token = manualInvoiceIssueRequestToken(self::ACCOUNT_A);
        $firstHash = str_repeat('a', 64);
        manualInvoiceClaimRequestToken($token, $firstHash, self::ACCOUNT_A);
        manualInvoiceCompleteRequestToken(
            $token,
            '33333333-3333-4333-8333-333333333333',
            self::ACCOUNT_A
        );

        $this->expectException(RuntimeException::class);
        manualInvoiceClaimRequestToken($token, str_repeat('b', 64), self::ACCOUNT_A);
    }

    public function testProcessingTokenCanOnlyResumeWithSamePayloadForDurableCheck(): void
    {
        $token = manualInvoiceIssueRequestToken(self::ACCOUNT_A);
        $hash = str_repeat('c', 64);
        $first = manualInvoiceClaimRequestToken($token, $hash, self::ACCOUNT_A);
        $resumed = manualInvoiceClaimRequestToken($token, $hash, self::ACCOUNT_A);

        $this->assertFalse($first['resumed']);
        $this->assertTrue($resumed['resumed']);
        $this->assertSame('claimed', $resumed['status']);
    }

    public function testPreflightReleaseMakesSameTokenSafelyRetryable(): void
    {
        $token = manualInvoiceIssueRequestToken(self::ACCOUNT_A);
        $hash = str_repeat('d', 64);
        manualInvoiceClaimRequestToken($token, $hash, self::ACCOUNT_A);
        manualInvoiceReleaseRequestToken($token, 'preflight', self::ACCOUNT_A);

        $retry = manualInvoiceClaimRequestToken($token, $hash, self::ACCOUNT_A);

        $this->assertSame('claimed', $retry['status']);
        $this->assertFalse($retry['resumed']);
    }

    public function testProcessingOrFailedTokenCannotBeClaimedAgain(): void
    {
        $processing = manualInvoiceIssueRequestToken(self::ACCOUNT_A);
        manualInvoiceClaimRequestToken($processing, '', self::ACCOUNT_A);
        try {
            manualInvoiceClaimRequestToken($processing, '', self::ACCOUNT_A);
            $this->fail('Processing request must be one-use.');
        } catch (RuntimeException $e) {
            $this->assertNotSame('', $e->getMessage());
        }
        manualInvoiceReleaseRequestToken($processing, 'test preflight', self::ACCOUNT_A);

        $failed = manualInvoiceIssueRequestToken(self::ACCOUNT_A);
        manualInvoiceClaimRequestToken($failed, '', self::ACCOUNT_A);
        manualInvoiceFailRequestToken($failed, 'uncertain', self::ACCOUNT_A);
        $this->expectException(RuntimeException::class);
        manualInvoiceClaimRequestToken($failed, '', self::ACCOUNT_A);
    }

    public function testUnknownManualRequestTokenFailsClosed(): void
    {
        $this->expectException(RuntimeException::class);
        manualInvoiceClaimRequestToken('not-issued', '', self::ACCOUNT_A);
    }

    public function testManualRequestTokenCannotCrossGibAccounts(): void
    {
        $token = manualInvoiceIssueRequestToken(self::ACCOUNT_A);

        $this->expectException(RuntimeException::class);
        manualInvoiceClaimRequestToken($token, str_repeat('e', 64), self::ACCOUNT_B);
    }

    public function testSameManualPayloadCannotBeClaimedThroughAnotherFormToken(): void
    {
        $hash = manualInvoicePayloadHash([
            'tarih' => '13/07/2026',
            'saat' => '12:00:00',
            'vknTckn' => '11111111111',
            'malHizmet' => ['Test'],
            'birimFiyat' => ['100'],
            'miktar' => ['1'],
            'kdvOrani' => ['20'],
        ]);
        $first = manualInvoiceIssueRequestToken(self::ACCOUNT_A);
        $second = manualInvoiceIssueRequestToken(self::ACCOUNT_A);
        manualInvoiceClaimRequestToken($first, $hash, self::ACCOUNT_A);

        $this->expectException(RuntimeException::class);
        manualInvoiceClaimRequestToken($second, $hash, self::ACCOUNT_A);
    }

    public function testCanonicalPayloadHashNormalizesNumericValuesAndKeyOrder(): void
    {
        $left = [
            'tarih' => '13/07/2026',
            'malHizmetListe' => [[
                'malHizmet' => 'Test',
                'miktar' => 1,
                'birimFiyat' => 100.0,
                'kdvOrani' => 20.000000,
            ]],
        ];
        $right = [
            'malHizmetListe' => [[
                'kdvOrani' => 20,
                'birimFiyat' => 100,
                'miktar' => 1.0,
                'malHizmet' => 'Test',
            ]],
            'tarih' => '13/07/2026',
        ];

        $this->assertSame(
            manualInvoiceCanonicalPayloadHash($left),
            manualInvoiceCanonicalPayloadHash($right)
        );
    }

    public function testVerifiedDeletionReconcilesOnlyMatchingAccountSessionEvidence(): void
    {
        $uuid = '33333333-3333-4333-8333-333333333333';
        $tokenA = manualInvoiceIssueRequestToken(self::ACCOUNT_A);
        manualInvoiceClaimRequestToken($tokenA, str_repeat('f', 64), self::ACCOUNT_A);
        manualInvoiceCompleteRequestToken($tokenA, $uuid, self::ACCOUNT_A);
        $tokenB = manualInvoiceIssueRequestToken(self::ACCOUNT_B);

        $changed = manualInvoiceReconcileDeletedRequestTokens([$uuid], [], self::ACCOUNT_A);

        $this->assertSame(1, $changed);
        $this->assertSame(
            'reconciled_deleted',
            $_SESSION['manual_invoice_requests'][$tokenA]['status']
        );
        $this->assertSame('issued', $_SESSION['manual_invoice_requests'][$tokenB]['status']);
    }

    public function testIssuedTokenCleanupNeverDropsUncertainEvidence(): void
    {
        manualInvoiceEnsureSession();
        $_SESSION['manual_invoice_requests']['old-uncertain'] = [
            'status' => 'uncertain',
            'created_at' => time() - 86400,
            'payload_hash' => str_repeat('a', 64),
            'uuid' => null,
            'account_key' => self::ACCOUNT_A,
        ];

        manualInvoiceIssueRequestToken(self::ACCOUNT_A);

        $this->assertArrayHasKey('old-uncertain', $_SESSION['manual_invoice_requests']);
    }
}
