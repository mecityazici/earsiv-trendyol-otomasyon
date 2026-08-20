<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../app/automation/trendyol.php';

/**
 * Trendyol compatibility regression tests. These tests are pure: no real DB and
 * no external HTTP endpoint is accessed.
 */
class TrendyolAutomationCompatibilityTest extends TestCase
{
    public function testCurrent2026PackageFieldsWinOverLegacyFields(): void
    {
        $fixture = json_decode(
            (string) file_get_contents(__DIR__ . '/fixtures/trendyol_orders_2026.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        $this->assertSame(459.8, automationTrendyolOrderTotal($fixture['content'][0]));
    }

    public function testCurrentLineFieldsAreUsedBeforeLegacyFallbacks(): void
    {
        $order = [
            'lines' => [
                [
                    'quantity' => 2,
                    'lineUnitPrice' => 49.95,
                    'amount' => 1.0,
                    'price' => 2.0,
                ],
                [
                    'quantity' => 3,
                    'lineGrossAmount' => 25.0,
                    'amount' => 3.0,
                ],
            ],
        ];

        $this->assertEqualsWithDelta(174.9, automationTrendyolOrderTotal($order), 0.00001);
    }

    public function testLegacyTotalsRemainSupported(): void
    {
        $this->assertSame(87.5, automationTrendyolOrderTotal([
            'grossAmount' => 87.5,
            'totalPrice' => 99.0,
        ]));
        $this->assertSame(42.0, automationTrendyolOrderTotal([
            'lines' => [['quantity' => 2, 'price' => 21]],
        ]));
    }

    public function testLookbackIsClampedToTrendyolMaximum(): void
    {
        $this->assertSame(1, automationClampTrendyolLookbackDays(0));
        $this->assertSame(7, automationClampTrendyolLookbackDays(7));
        $this->assertSame(14, automationClampTrendyolLookbackDays(60));
    }

    public function testStatusesAreNormalizedAgainstCurrentTrendyolContract(): void
    {
        $this->assertSame(
            ['Created', 'Delivered'],
            trendyolNormalizePackageStatuses(['Created', 'Repack', 'Delivered', 'Created'])
        );
        $this->assertSame(
            trendyolDefaultUninvoicedStatuses(),
            trendyolNormalizePackageStatuses(['Awaiting', 'Invoiced', 'Repack'], true)
        );
        $this->assertNotContains('Awaiting', trendyolDefaultUninvoicedStatuses());
        $this->assertNotContains('Invoiced', trendyolDefaultUninvoicedStatuses());
        $this->assertNotContains('Repack', trendyolPackageStatusAllowlist());
    }

    public function testAutomationInvoiceStatusesRejectTamperedValues(): void
    {
        $this->assertSame(
            ['Delivered', 'Created'],
            automationNormalizeTrendyolInvoiceStatuses(['Delivered', 'Cancelled', 'Created'])
        );
        $this->assertSame(['Delivered'], automationNormalizeTrendyolInvoiceStatuses(['Awaiting']));
        $this->assertTrue(trendyolIsAwaitingStatus('awaiting'));
        $this->assertFalse(trendyolIsAwaitingStatus('Created'));
    }

    public function testClassicResultWindowDetectsPossibleTruncation(): void
    {
        $this->assertFalse(trendyolClassicResultWindowReached([
            'totalPages' => 49,
            'totalElements' => 9800,
        ]));
        $this->assertTrue(trendyolClassicResultWindowReached([
            'totalPages' => 50,
            'totalElements' => 10000,
        ]));
        $this->assertTrue(trendyolClassicResultWindowReached([
            'totalPages' => 51,
            'totalElements' => 10001,
        ]));
    }

    public function testStreamPackageFiltersMatchManualPackageFields(): void
    {
        $orders = [
            ['shipmentPackageId' => 101, 'orderNumber' => 'A', 'supplierId' => 7, 'status' => 'Delivered'],
            ['shipmentPackageId' => 102, 'orderNumber' => 'B', 'supplierId' => 7, 'status' => 'Created'],
            ['shipmentPackageId' => 103, 'orderNumber' => 'A', 'supplierId' => 8, 'status' => 'Delivered'],
        ];

        $this->assertSame(
            [101],
            array_column(trendyolFilterStreamPackages($orders, [
                'status' => 'Delivered',
                'orderNumber' => 'A',
                'supplierId' => '7',
                'shipmentPackageIds' => '101, 999',
            ]), 'shipmentPackageId')
        );
    }

    public function testUnknownZeroTotalCannotBeAutoApproved(): void
    {
        $this->assertFalse(automationTrendyolAmountIsAutoApprovable(0.0, 500.0));
        $this->assertTrue(automationTrendyolAmountIsAutoApprovable(499.99, 500.0));
        $this->assertFalse(automationTrendyolAmountIsAutoApprovable(500.0, 500.0));
    }

    public function testPaginatorFetchesAllPagesAndDeduplicatesPackages(): void
    {
        $responses = [
            0 => [
                'content' => [
                    ['shipmentPackageId' => 101, 'packageTotalPrice' => 10],
                    ['shipmentPackageId' => 102, 'packageTotalPrice' => 20],
                ],
                'totalPages' => 3,
                'last' => false,
            ],
            1 => [
                'content' => [
                    ['shipmentPackageId' => 102, 'packageTotalPrice' => 20],
                    ['shipmentPackageId' => 103, 'packageTotalPrice' => 30],
                ],
                'totalPages' => 3,
                'last' => false,
            ],
            2 => [
                'content' => [
                    ['shipmentPackageId' => 104, 'packageTotalPrice' => 40],
                ],
                'totalPages' => 3,
                'last' => true,
            ],
        ];
        $requestedPages = [];
        $throttles = [];
        $fetcher = static function (array $params, array $config, ?string &$error) use (&$requestedPages, $responses): ?array {
            $requestedPages[] = (int) $params['page'];
            return $responses[(int) $params['page']] ?? null;
        };
        $throttle = static function (int $microseconds) use (&$throttles): void {
            $throttles[] = $microseconds;
        };

        $error = null;
        $result = automationFetchTrendyolOrderPages(
            ['page' => 0, 'size' => 200],
            [],
            $error,
            $fetcher,
            $throttle
        );

        $this->assertNull($error);
        $this->assertNotNull($result);
        $this->assertSame([0, 1, 2], $requestedPages);
        $this->assertSame([101, 102, 103, 104], array_column($result['content'], 'shipmentPackageId'));
        $this->assertSame(3, $result['pagesFetched']);
        $this->assertSame(1, $result['duplicatesSkipped']);
        $this->assertSame([2100000, 2100000], $throttles);
    }

    public function testPaginatorRetriesAFailedPageWithinBound(): void
    {
        $calls = 0;
        $throttles = [];
        $fetcher = static function (array $params, array $config, ?string &$error) use (&$calls): ?array {
            $calls++;
            if ($calls === 1) {
                $error = 'temporary';
                return null;
            }
            return ['content' => [], 'totalPages' => 1, 'last' => true];
        };
        $error = null;
        $result = automationFetchTrendyolOrderPages(
            ['page' => 0],
            [],
            $error,
            $fetcher,
            static function (int $microseconds) use (&$throttles): void {
                $throttles[] = $microseconds;
            },
            100,
            3
        );

        $this->assertNotNull($result);
        $this->assertNull($error);
        $this->assertSame(2, $calls);
        $this->assertSame([2100000], $throttles);
    }

    public function testPaginatorDoesNotRetry429OutsideCentralHttpPolicy(): void
    {
        $calls = 0;
        $fetcher = static function (array $params, array $config, ?string &$error) use (&$calls): ?array {
            $calls++;
            $error = 'HTTP 429 - Request limit exceeded';
            return null;
        };
        $error = null;
        $result = automationFetchTrendyolOrderPages(
            ['page' => 0],
            [],
            $error,
            $fetcher,
            static function (int $microseconds): void {}
        );

        $this->assertNull($result);
        $this->assertSame(1, $calls);
        $this->assertStringContainsString('HTTP 429', (string) $error);
    }

    public function testStreamKeepsFiltersStableAndUsesOpaqueCursor(): void
    {
        $responses = [
            '' => [
                'hasMore' => true,
                'nextCursor' => 'opaque-cursor-1',
                'size' => 2,
                'content' => [
                    ['shipmentPackageId' => 101],
                    ['shipmentPackageId' => 102],
                ],
            ],
            'opaque-cursor-1' => [
                'hasMore' => false,
                'nextCursor' => 'ignored-at-end',
                'size' => 2,
                'content' => [
                    ['shipmentPackageId' => 102],
                    ['shipmentPackageId' => 103],
                ],
            ],
        ];
        $requests = [];
        $throttles = [];
        $fetcher = static function (array $params, array $config, ?string &$error) use (&$requests, $responses): ?array {
            $requests[] = $params;
            $cursor = (string) ($params['nextCursor'] ?? '');
            return $responses[$cursor] ?? null;
        };
        $error = null;
        $result = automationFetchTrendyolOrderStream(
            [
                'size' => 200,
                'packageItemStatuses' => 'Delivered',
                'lastModifiedStartDate' => 1000,
                'lastModifiedEndDate' => 2000,
            ],
            [],
            $error,
            $fetcher,
            static function (int $microseconds) use (&$throttles): void {
                $throttles[] = $microseconds;
            }
        );

        $this->assertNull($error);
        $this->assertNotNull($result);
        $this->assertSame([101, 102, 103], array_column($result['content'], 'shipmentPackageId'));
        $this->assertSame(2, $result['streamRequests']);
        $this->assertSame(1, $result['duplicatesSkipped']);
        $this->assertArrayNotHasKey('nextCursor', $requests[0]);
        $this->assertSame('opaque-cursor-1', $requests[1]['nextCursor']);
        foreach (['size', 'packageItemStatuses', 'lastModifiedStartDate', 'lastModifiedEndDate'] as $filter) {
            $this->assertSame($requests[0][$filter], $requests[1][$filter]);
        }
        $this->assertSame([5000000], $throttles);
    }

    public function testPaginatorRejectsRepeatedPagesInsteadOfLooping(): void
    {
        $page = [
            'content' => [['shipmentPackageId' => 101]],
            'totalPages' => 2,
            'last' => false,
        ];
        $fetcher = static function (array $params, array $config, ?string &$error) use ($page): array {
            return $page;
        };
        $error = null;

        $result = automationFetchTrendyolOrderPages(
            ['page' => 0],
            [],
            $error,
            $fetcher,
            static function (int $microseconds): void {}
        );

        $this->assertNull($result);
        $this->assertStringContainsString('tekrar', (string) $error);
    }

    public function testPaginatorRejectsAnUnboundedPageCount(): void
    {
        $fetcher = static function (array $params, array $config, ?string &$error): array {
            return [
                'content' => [['shipmentPackageId' => 101]],
                'totalPages' => 101,
                'last' => false,
            ];
        };
        $error = null;

        $result = automationFetchTrendyolOrderPages(
            ['page' => 0],
            [],
            $error,
            $fetcher,
            static function (int $microseconds): void {},
            100
        );

        $this->assertNull($result);
        $this->assertStringContainsString('guvenlik siniri', (string) $error);
    }
}
