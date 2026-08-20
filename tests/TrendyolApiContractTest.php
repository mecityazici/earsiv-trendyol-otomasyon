<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

if (session_status() !== PHP_SESSION_ACTIVE) {
    ini_set('session.save_path', sys_get_temp_dir());
}
require_once __DIR__ . '/../app/bootstrap.php';
require_once __DIR__ . '/../app/automation/state_machine.php';

final class TrendyolApiContractTest extends TestCase
{
    public function testClassicGmt3CalendarDayMatchesOfficialScalarContract(): void
    {
        $range = toTrendyolApiDateRange('2026-07-10', '2026-07-10');

        $this->assertSame(1783641600000, $range['start']);
        $this->assertSame(1783727999999, $range['end']);
    }

    public function testOrderAndLastModifiedTimestampsUseTheirDocumentedSemantics(): void
    {
        $this->assertSame(
            ['04/11/2025', '10:48:53'],
            trendyolOrderDateParts(1762253333685)
        );
        $this->assertSame(
            ['11/11/2025', '15:50:08'],
            trendyolUnixDateParts(1762865408581)
        );
        $this->assertSame(1000, trendyolNormalizeTimestampForFilter(1000, 'lastModifiedDate'));
        $this->assertSame(-10799000, trendyolNormalizeTimestampForFilter(1000, 'orderDate'));
        $this->assertSame(1000, trendyolFilterBoundaryForField(1000, 'lastModifiedDate'));
        $this->assertSame(10801000, trendyolFilterBoundaryForField(1000, 'orderDate'));
    }

    public function testGibOrderReferenceKeepsOriginalTrendyolDateWhenInvoiceDateIsOverridden(): void
    {
        $order = [
            'orderNumber' => '  ORDER-123  ',
            'orderDate' => 1762253333685,
            'invoiceAddress' => [],
            'lines' => [],
        ];

        $reference = trendyolGibOrderReferenceFields($order);
        $invoice = automationBuildInvoiceArrayFromOrder($order, '20/07/2026');

        $this->assertSame([
            'siparisNumarasi' => 'ORDER-123',
            'siparisTarihi' => '04/11/2025',
        ], $reference);
        $this->assertSame('20/07/2026', $invoice['tarih']);
        $this->assertSame('ORDER-123', $invoice['siparisNumarasi']);
        $this->assertSame('04/11/2025', $invoice['siparisTarihi']);
    }

    public function testGibOrderReferenceNeverInventsDateForIncompleteTrendyolData(): void
    {
        $this->assertSame(
            ['siparisNumarasi' => '', 'siparisTarihi' => ''],
            trendyolGibOrderReferenceFields(['orderNumber' => 'ORDER-123'])
        );
        $this->assertSame(
            ['siparisNumarasi' => '', 'siparisTarihi' => ''],
            trendyolGibOrderReferenceFields(['orderDate' => 1762253333685])
        );
    }

    public function testClassicDateValidationIsStrictAndBounded(): void
    {
        $this->assertStringContainsString(
            'geçersiz',
            (string) validateTrendyolLegacyDateRange('2026-02-30', '2026-03-01')
        );
        $this->assertStringContainsString(
            'büyük',
            (string) validateTrendyolLegacyDateRange('2026-07-11', '2026-07-10')
        );

        $timezone = new DateTimeZone('Europe/Istanbul');
        $end = new DateTimeImmutable('today', $timezone);
        $start = $end->modify('-14 days');
        $this->assertStringContainsString(
            '14 günlük',
            (string) validateTrendyolLegacyDateRange($start->format('Y-m-d'), $end->format('Y-m-d'))
        );
    }

    public function testStreamDateValidationUsesFourteenDaysAndThreeMonthHistory(): void
    {
        $timezone = new DateTimeZone('Europe/Istanbul');
        $today = new DateTimeImmutable('today', $timezone);

        $this->assertNull(validateTrendyolStreamDateRange(
            $today->modify('-13 days')->format('Y-m-d'),
            $today->format('Y-m-d')
        ));
        $this->assertStringContainsString(
            '14 günlük',
            (string) validateTrendyolStreamDateRange(
                $today->modify('-14 days')->format('Y-m-d'),
                $today->format('Y-m-d')
            )
        );
        $this->assertStringContainsString(
            'üç aylık',
            (string) validateTrendyolStreamDateRange(
                trendyolSubtractCalendarMonthsClamped($today, 3)->modify('-1 day')->format('Y-m-d'),
                trendyolSubtractCalendarMonthsClamped($today, 3)->format('Y-m-d')
            )
        );
    }

    public function testCalendarMonthCutoffClampsAtMonthEnd(): void
    {
        $timezone = new DateTimeZone('Europe/Istanbul');
        $this->assertSame(
            '2026-02-28',
            trendyolSubtractCalendarMonthsClamped(
                new DateTimeImmutable('2026-05-31', $timezone),
                3
            )->format('Y-m-d')
        );
        $this->assertSame(
            '2024-02-29',
            trendyolSubtractCalendarMonthsClamped(
                new DateTimeImmutable('2024-05-31', $timezone),
                3
            )->format('Y-m-d')
        );
    }

    public function testRateLimitBucketSeparatesSellerEnvironmentAndService(): void
    {
        $base = trendyolRateLimitBucketKey('https://apigw.trendyol.com', '100001', 'shipment-packages-read');

        $this->assertSame(
            $base,
            trendyolRateLimitBucketKey('https://APIGW.TRENDYOL.COM/', '100001', 'shipment-packages-read')
        );
        $this->assertNotSame(
            $base,
            trendyolRateLimitBucketKey('https://stageapigw.trendyol.com', '100001', 'shipment-packages-read')
        );
        $this->assertNotSame(
            $base,
            trendyolRateLimitBucketKey('https://apigw.trendyol.com', '100002', 'shipment-packages-read')
        );
        $this->assertNotSame(
            $base,
            trendyolRateLimitBucketKey('https://apigw.trendyol.com', '100001', 'invoice-upload')
        );
    }

    public function testUserAgentFallsBackToOfficialSelfIntegrationFormat(): void
    {
        $this->assertSame('', trendyolNormalizeUserAgent('', 'SelfIntegration'));
        $this->assertSame('100001 - Acme1', trendyolNormalizeUserAgent('100001', '100001 - Acme1'));
        $this->assertSame(
            '100001 - SelfIntegration',
            trendyolNormalizeUserAgent('100001', '100001 - mail@example.com')
        );
        $this->assertSame(
            '100001 - SelfIntegration',
            trendyolNormalizeUserAgent('100001', '999999 - SelfIntegration')
        );
        $this->assertSame(
            '100001 - SelfIntegration',
            trendyolNormalizeUserAgent('100001', ['invalid'])
        );
    }

    public function testRateLimitDecisionHonoursBothSpacingAndGlobalCooldown(): void
    {
        $this->assertSame(
            ['waitMs' => 1500, 'nextAllowedAtMs' => 11500],
            trendyolRateLimitDecision(10000, 11500, 0, 2100)
        );
        $this->assertSame(
            ['waitMs' => 5000, 'nextAllowedAtMs' => 15000],
            trendyolRateLimitDecision(10000, 11000, 15000, 2100)
        );
        $this->assertSame(
            ['waitMs' => 0, 'nextAllowedAtMs' => 12100],
            trendyolRateLimitDecision(10000, 9000, 0, 2100)
        );
    }

    public function testRetryAfterSupportsSecondsAndHttpDate(): void
    {
        $nowMs = 1700000000000;

        $this->assertSame(60000, trendyolParseRetryAfterMs('60', $nowMs));
        $this->assertSame(
            42000,
            trendyolParseRetryAfterMs(gmdate(DATE_RFC7231, intdiv($nowMs, 1000) + 42), $nowMs)
        );
        $this->assertNull(trendyolParseRetryAfterMs('not-a-delay', $nowMs));
        $this->assertSame(60000, trendyolFallback429DelayMs(1, 0));
        $this->assertSame(120000, trendyolFallback429DelayMs(2, 0));
    }
}
