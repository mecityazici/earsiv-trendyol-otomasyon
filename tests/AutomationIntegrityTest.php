<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/automation/integrity.php';
require_once __DIR__ . '/../app/automation/db.php';

use Mlevent\Fatura\Models\InvoiceModel;
use Mlevent\Fatura\Exceptions\BadResponseException;
use Mlevent\Fatura\Exceptions\DraftCorrelationException;
use Mlevent\Fatura\Exceptions\DraftPreflightException;
use Mlevent\Fatura\Exceptions\DraftRejectedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AutomationIntegrityTest extends TestCase
{
    public static function routeCases(): array
    {
        return [
            'registered corporate uses e-archive' => [[
                'commercial' => true,
                'invoiceAddress' => ['eInvoiceAvailable' => true, 'taxNumber' => '1234567890'],
            ], 'e_archive'],
            'explicitly unavailable can use e-archive' => [[
                'commercial' => true,
                'invoiceAddress' => ['eInvoiceAvailable' => false, 'taxNumber' => '1234567890'],
            ], 'e_archive'],
            'corporate without marker uses e-archive' => [[
                'commercial' => true,
                'invoiceAddress' => ['taxNumber' => '1234567890'],
            ], 'e_archive'],
            'legacy company signal uses e-archive' => [[
                'invoiceAddress' => ['company' => 'Ornek A.S.'],
            ], 'e_archive'],
            'legacy ten digit VKN signal uses e-archive' => [[
                'invoiceAddress' => [
                    'taxNumber' => '1234567890',
                    'eInvoiceAvailable' => true,
                ],
            ], 'e_archive'],
            'legacy order level VKN signal uses e-archive' => [[
                'taxNumber' => '1234567890',
                'invoiceAddress' => ['eInvoiceAvailable' => true],
            ], 'e_archive'],
            'legacy eleven digit TCKN is not a corporate signal' => [[
                'invoiceAddress' => [
                    'taxNumber' => '11111111111',
                    'eInvoiceAvailable' => true,
                ],
            ], 'e_invoice'],
            'individual remains backwards compatible' => [[
                'commercial' => false,
                'invoiceAddress' => ['taxNumber' => '11111111111'],
            ], 'e_archive'],
            'registered individual keeps e-invoice route' => [[
                'commercial' => false,
                'invoiceAddress' => ['eInvoiceAvailable' => true],
            ], 'e_invoice'],
            'string corporate boolean is normalized' => [[
                'commercial' => 'true',
                'invoiceAddress' => ['eInvoiceAvailable' => 'true'],
            ], 'e_archive'],
            'corporate invalid marker still uses e-archive' => [[
                'commercial' => true,
                'invoiceAddress' => ['eInvoiceAvailable' => 'unknown'],
            ], 'e_archive'],
            'invalid marker stays fail closed for individual flag' => [[
                'commercial' => false,
                'invoiceAddress' => ['eInvoiceAvailable' => 'unknown'],
            ], 'manual_review'],
            'null marker stays fail closed for individual flag' => [[
                'commercial' => false,
                'invoiceAddress' => ['eInvoiceAvailable' => null],
            ], 'manual_review'],
        ];
    }

    #[DataProvider('routeCases')]
    public function testInvoiceRouteUsesExplicitTrendyolRegistrationMarker(array $order, string $expected): void
    {
        $this->assertSame($expected, automationTrendyolInvoiceRoute($order)['route']);
    }

    public function testLineConversionPreservesGrossTotalAcrossQuantityRounding(): void
    {
        $line = automationBuildInvoiceLine([
            'productName' => 'Test',
            'quantity' => 7,
            'vatRate' => 20,
            'lineUnitPrice' => 1.00,
        ]);
        $model = InvoiceModel::new([
            'vknTckn' => '11111111111',
            'malHizmetListe' => [$line],
        ]);

        $this->assertSame(7.0, $model->getPaymentTotal());
        $this->assertTrue(automationAmountsMatch(7.0, $model->getPaymentTotal()));
    }

    public function testRecipientIdentitySkipsEmptyAddressTaxNumber(): void
    {
        $order = [
            'identityNumber' => '11111111111',
            'invoiceAddress' => [
                'taxNumber' => '',
            ],
        ];

        $this->assertSame('11111111111', automationTrendyolRecipientIdentity($order));
        $this->assertSame('22222222222', automationTrendyolRecipientIdentity([
            'tcIdentityNumber' => '22222222222',
            'invoiceAddress' => ['taxNumber' => ''],
        ]));
    }

    public function testRecipientIdentityAcceptsOnlyTenOrElevenDigits(): void
    {
        $this->assertSame('1234567890', automationTrendyolRecipientIdentity([
            'invoiceAddress' => ['taxNumber' => ' 123 456 7890 '],
        ]));
        $this->assertSame('', automationTrendyolRecipientIdentity([
            'identityNumber' => '***********',
            'invoiceAddress' => ['taxNumber' => ''],
        ]));
        $this->assertSame('', automationTrendyolRecipientIdentity([
            'identityNumber' => '11111111111',
            'invoiceAddress' => ['taxNumber' => 'INVALID'],
        ]), 'a populated malformed higher-priority identity must fail closed');
        $this->assertFalse(automationIsValidVknTckn('123'));
        $this->assertTrue(automationIsValidVknTckn('11111111111'));
    }

    public function testLineConversionRejectsInvalidQuantityAndAmountBeforeDraft(): void
    {
        try {
            automationBuildInvoiceLine([
                'productName' => 'Test', 'quantity' => 0, 'vatRate' => 20, 'lineUnitPrice' => 10,
            ]);
            $this->fail('Sifir miktar kabul edilmemeliydi.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('miktar', $e->getMessage());
        }

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('pozitif brut tutar');
        automationBuildInvoiceLine([
            'productName' => 'Test', 'quantity' => 1, 'vatRate' => 20, 'lineUnitPrice' => 0,
        ]);
    }

    public function testIntegrityAcceptsReconciledArchiveInvoice(): void
    {
        $order = [
            'commercial' => false,
            'currencyCode' => 'TRY',
            'packageTotalPrice' => 7.0,
            'invoiceAddress' => ['taxNumber' => '11111111111', 'countryCode' => 'TR'],
            'shipmentAddress' => ['countryCode' => 'TR'],
            'lines' => [[
                'productName' => 'Test', 'quantity' => 7, 'vatRate' => 20, 'lineUnitPrice' => 1.0,
            ]],
        ];
        $model = InvoiceModel::new([
            'vknTckn' => '11111111111',
            'malHizmetListe' => [automationBuildInvoiceLine($order['lines'][0])],
        ]);

        automationAssertInvoiceIntegrity($order, ['total_amount' => 7.0, 'currency' => 'TRY'], $model);
        $this->addToAssertionCount(1);
    }

    public function testIntegrityRejectsStoredAmountMismatchBeforeDraft(): void
    {
        $order = [
            'commercial' => false,
            'identityNumber' => '11111111111',
            'currencyCode' => 'TRY',
            'packageTotalPrice' => 100.0,
            'invoiceAddress' => ['countryCode' => 'TR'],
            'shipmentAddress' => ['countryCode' => 'TR'],
        ];
        $model = InvoiceModel::new([
            'vknTckn' => '11111111111',
            'malHizmetListe' => [automationBuildInvoiceLine([
                'productName' => 'Test', 'quantity' => 1, 'vatRate' => 20, 'lineUnitPrice' => 100,
            ])],
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('onaylanan DB kaydi 10.00 TL');
        automationAssertInvoiceIntegrity($order, ['total_amount' => 10.0, 'currency' => 'TRY'], $model);
    }

    public function testIntegrityAcceptsCorporateEInvoiceMarkerAsEArchive(): void
    {
        $order = [
            'commercial' => true,
            'currencyCode' => 'TRY',
            'packageTotalPrice' => 100.0,
            'invoiceAddress' => [
                'eInvoiceAvailable' => true, 'taxNumber' => '1234567890', 'countryCode' => 'TR',
            ],
            'shipmentAddress' => ['countryCode' => 'TR'],
        ];
        $model = InvoiceModel::new([
            'vknTckn' => '1234567890',
            'malHizmetListe' => [automationBuildInvoiceLine([
                'productName' => 'Test', 'quantity' => 1, 'vatRate' => 20, 'lineUnitPrice' => 100,
            ])],
        ]);

        automationAssertInvoiceIntegrity($order, ['total_amount' => 100.0, 'currency' => 'TRY'], $model);
        $this->addToAssertionCount(1);
    }

    public function testIntegrityRejectsInvoiceModelTotalMismatchBeforeDraft(): void
    {
        $order = [
            'commercial' => false,
            'identityNumber' => '11111111111',
            'currencyCode' => 'TRY',
            'packageTotalPrice' => 100.0,
            'invoiceAddress' => ['countryCode' => 'TR'],
            'shipmentAddress' => ['countryCode' => 'TR'],
        ];
        $model = InvoiceModel::new([
            'vknTckn' => '11111111111',
            'malHizmetListe' => [automationBuildInvoiceLine([
                'productName' => 'Eksik satir', 'quantity' => 1, 'vatRate' => 20, 'lineUnitPrice' => 90,
            ])],
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('olusturulacak fatura 90.00 TL');
        automationAssertInvoiceIntegrity($order, ['total_amount' => 100.0, 'currency' => 'TRY'], $model);
    }

    public function testIntegrityRejectsForeignDeliveryCountryBeforeDraft(): void
    {
        $order = [
            'commercial' => false,
            'identityNumber' => '11111111111',
            'currencyCode' => 'TRY',
            'packageTotalPrice' => 100.0,
            'invoiceAddress' => ['countryCode' => 'TR'],
            'shipmentAddress' => ['countryCode' => 'DE'],
        ];
        $model = InvoiceModel::new([
            'vknTckn' => '11111111111',
            'malHizmetListe' => [automationBuildInvoiceLine([
                'productName' => 'Test', 'quantity' => 1, 'vatRate' => 20, 'lineUnitPrice' => 100,
            ])],
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('fatura=TR, teslimat=DE');
        automationAssertInvoiceIntegrity($order, ['total_amount' => 100.0, 'currency' => 'TRY'], $model);
    }

    public function testIntegrityFailsClosedWhenCountryOrStoredCurrencyIsMissing(): void
    {
        $order = [
            'commercial' => false,
            'identityNumber' => '11111111111',
            'currencyCode' => 'TRY',
            'packageTotalPrice' => 100.0,
            'invoiceAddress' => ['countryCode' => 'TR'],
            'shipmentAddress' => [],
        ];
        $model = InvoiceModel::new([
            'vknTckn' => '11111111111',
            'malHizmetListe' => [automationBuildInvoiceLine([
                'productName' => 'Test', 'quantity' => 1, 'vatRate' => 20, 'lineUnitPrice' => 100,
            ])],
        ]);

        try {
            automationAssertInvoiceIntegrity($order, ['total_amount' => 100.0, 'currency' => 'TRY'], $model);
            $this->fail('Eksik teslimat ulkesi kabul edilmemeliydi.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('teslimat=eksik', $e->getMessage());
        }

        $order['shipmentAddress'] = ['countryCode' => 'TR'];
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('kayit=');
        automationAssertInvoiceIntegrity($order, ['total_amount' => 100.0], $model);
    }

    public function testCompareAndSwapPreventsStaleSecondClaim(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE automation_orders (
            id INTEGER PRIMARY KEY, state TEXT NOT NULL, invoice_uuid TEXT NULL, updated_at TEXT NULL
        )');
        $pdo->exec("INSERT INTO automation_orders (id, state) VALUES (1, 'pending_approval')");

        $this->assertTrue(automationCompareAndSwapState(
            $pdo, 'order', 1, 'pending_approval', 'creating_invoice', ['invoice_uuid' => 'claim-1']
        ));
        $this->assertFalse(automationCompareAndSwapState(
            $pdo, 'order', 1, 'pending_approval', 'creating_invoice', ['invoice_uuid' => 'claim-2']
        ));
        $row = $pdo->query('SELECT state, invoice_uuid FROM automation_orders WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('creating_invoice', $row['state']);
        $this->assertSame('claim-1', $row['invoice_uuid']);
    }

    public function testPostRequestAmbiguityCannotFallBackToNormalRetry(): void
    {
        $this->assertTrue(automationCreationFailureIsUncertain(
            new DraftCorrelationException('UUID belirsiz'), true
        ));
        $this->assertTrue(automationCreationFailureIsUncertain(
            new BadResponseException('timeout'), true
        ));
        $this->assertTrue(automationCreationFailureIsUncertain(
            new RuntimeException('bilinmeyen hata'), true
        ));
        $this->assertTrue(automationCreationFailureIsUncertain(
            new BadResponseException('bos veya bozuk cevap'), true
        ));
        $this->assertTrue(automationCreationFailureIsUncertain(
            new DraftRejectedException('portal kesin reddi', [], new stdClass()), true
        ));
        $this->assertFalse(automationCreationFailureIsUncertain(
            new DraftPreflightException('istek gonderilmedi'), true
        ));
        $this->assertFalse(automationCreationFailureIsUncertain(
            new RuntimeException('pre-request dogrulama'), false
        ));
    }

    public function testClassifySendsRegisteredIndividualToReviewNotPending(): void
    {
        $classified = automationClassifyOrderQueue([
            'commercial' => false,
            'currencyCode' => 'TRY',
            'invoiceAddress' => [
                'eInvoiceAvailable' => true,
                'taxNumber' => '11111111111',
                'countryCode' => 'TR',
            ],
            'shipmentAddress' => ['countryCode' => 'TR'],
            'lines' => [['productName' => 'Urun', 'quantity' => 1, 'vatRate' => 20, 'lineUnitPrice' => 10]],
        ]);
        $this->assertSame('needs_review', $classified['queue']);
        $this->assertSame('e_invoice', $classified['route']);
    }

    public function testClassifySendsInvalidMarkerToReview(): void
    {
        $classified = automationClassifyOrderQueue([
            'commercial' => false,
            'currencyCode' => 'TRY',
            'invoiceAddress' => [
                'eInvoiceAvailable' => 'unknown',
                'taxNumber' => '11111111111',
                'countryCode' => 'TR',
            ],
            'shipmentAddress' => ['countryCode' => 'TR'],
        ]);
        $this->assertSame('needs_review', $classified['queue']);
        $this->assertSame('manual_review', $classified['route']);
    }

    public function testClassifySendsMissingVknToReview(): void
    {
        $classified = automationClassifyOrderQueue([
            'commercial' => false,
            'currencyCode' => 'TRY',
            'invoiceAddress' => [
                'eInvoiceAvailable' => false,
                'countryCode' => 'TR',
            ],
            'shipmentAddress' => ['countryCode' => 'TR'],
            'lines' => [['productName' => 'Urun', 'quantity' => 1, 'vatRate' => 20, 'lineUnitPrice' => 10]],
        ]);
        $this->assertSame('needs_review', $classified['queue']);
        $this->assertStringContainsString('VKN/TCKN', $classified['reason']);
    }

    public function testClassifyKeepsDomesticEArchiveInvoiceable(): void
    {
        $classified = automationClassifyOrderQueue([
            'commercial' => false,
            'currencyCode' => 'TRY',
            'invoiceAddress' => [
                'eInvoiceAvailable' => false,
                'taxNumber' => '11111111111',
                'countryCode' => 'TR',
            ],
            'shipmentAddress' => ['countryCode' => 'TR'],
            'lines' => [['productName' => 'Urun', 'quantity' => 1, 'vatRate' => 20, 'lineUnitPrice' => 100]],
        ]);
        $this->assertSame('invoiceable', $classified['queue']);
        $this->assertSame('e_archive', $classified['route']);
    }

    public function testClassifySendsForeignOrderToReview(): void
    {
        $classified = automationClassifyOrderQueue([
            'commercial' => false,
            'currencyCode' => 'EUR',
            'invoiceAddress' => [
                'eInvoiceAvailable' => false,
                'taxNumber' => '11111111111',
                'countryCode' => 'DE',
            ],
            'shipmentAddress' => ['countryCode' => 'DE'],
            'lines' => [['productName' => 'Urun', 'quantity' => 1, 'vatRate' => 20, 'lineUnitPrice' => 10]],
        ]);
        $this->assertSame('needs_review', $classified['queue']);
    }

    public function testExcludePendingOrderLeavesRemainingBatchOrders(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE automation_orders (
            id INTEGER PRIMARY KEY, batch_id INTEGER NULL, state TEXT NOT NULL,
            error_message TEXT NULL, updated_at TEXT NULL
        )');
        $pdo->exec('CREATE TABLE automation_batches (
            id INTEGER PRIMARY KEY, state TEXT NOT NULL, order_count INTEGER NOT NULL DEFAULT 0,
            updated_at TEXT NULL
        )');
        $pdo->exec('CREATE TABLE automation_log (
            id INTEGER PRIMARY KEY, order_id INTEGER NULL, batch_id INTEGER NULL,
            from_state TEXT NULL, to_state TEXT NULL, level TEXT NULL, message TEXT NULL, created_at TEXT NULL
        )');
        $pdo->exec("INSERT INTO automation_batches (id, state, order_count) VALUES (7, 'pending_approval', 2)");
        $pdo->exec("INSERT INTO automation_orders (id, batch_id, state) VALUES (1, 7, 'pending_approval')");
        $pdo->exec("INSERT INTO automation_orders (id, batch_id, state) VALUES (2, 7, 'pending_approval')");

        $result = automationExcludePendingOrderFromBatch($pdo, 1, 'test exclude');
        $this->assertSame(1, $result['remaining']);
        $this->assertSame(7, $result['batch_id']);
        $this->assertFalse($result['batch_closed']);
        $this->assertSame('rejected', $pdo->query('SELECT state FROM automation_orders WHERE id = 1')->fetchColumn());
        $this->assertSame('test exclude', $pdo->query('SELECT error_message FROM automation_orders WHERE id = 1')->fetchColumn());
        $this->assertSame('pending_approval', $pdo->query('SELECT state FROM automation_orders WHERE id = 2')->fetchColumn());
        $this->assertSame('pending_approval', $pdo->query('SELECT state FROM automation_batches WHERE id = 7')->fetchColumn());
        $this->assertSame(1, (int) $pdo->query('SELECT order_count FROM automation_batches WHERE id = 7')->fetchColumn());
    }
}
