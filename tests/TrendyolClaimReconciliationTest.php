<?php

declare(strict_types=1);

require_once __DIR__ . '/../app/bootstrap.php';

use PHPUnit\Framework\TestCase;

final class TrendyolClaimReconciliationTest extends TestCase
{
    private const PACKAGE_ID = 4017264140;
    private const TOKEN = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const UUID = '33333333-3333-4333-8333-333333333333';

    private function pdo(): PDO
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE gib_trendyol_invoice_claims (
            shipment_package_id INTEGER PRIMARY KEY,
            claim_token TEXT NOT NULL,
            status TEXT NOT NULL,
            uuid TEXT NULL,
            claimed_at TEXT NOT NULL,
            expires_at TEXT NULL,
            updated_at TEXT NOT NULL,
            last_error TEXT NULL
        )');
        $pdo->exec('CREATE TABLE gib_trendyol_invoice_queue (
            uuid TEXT PRIMARY KEY,
            shipment_package_id INTEGER UNIQUE,
            order_number TEXT NULL,
            line_count INTEGER NULL,
            created_at TEXT NULL,
            downloaded_at TEXT NULL,
            pdf_path TEXT NULL,
            signed INTEGER NOT NULL DEFAULT 0,
            archived INTEGER NOT NULL DEFAULT 0,
            last_error TEXT NULL
        )');
        $pdo->exec('CREATE TABLE automation_orders (
            id INTEGER PRIMARY KEY,
            batch_id INTEGER NULL,
            shipment_package_id INTEGER NULL,
            trendyol_order_number TEXT NOT NULL DEFAULT \'\',
            customer_tckn TEXT NULL,
            state TEXT NOT NULL DEFAULT \'pending_approval\',
            invoice_uuid TEXT NULL,
            error_message TEXT NULL,
            updated_at TEXT NULL
        )');
        $insert = $pdo->prepare('INSERT INTO gib_trendyol_invoice_claims
            (shipment_package_id, claim_token, status, uuid, claimed_at, expires_at, updated_at, last_error)
            VALUES (?, ?, \'uncertain\', NULL, \'2026-07-21 10:00:00\', NULL, \'2026-07-21 10:00:01\', \'unknown\')');
        $insert->execute([self::PACKAGE_ID, self::TOKEN]);
        return $pdo;
    }

    public function testVerifiedDraftIsAdoptedAtomically(): void
    {
        $pdo = $this->pdo();
        $error = null;

        $this->assertTrue(reconcileGibTrendyolInvoiceClaimWithPdo(
            $pdo,
            self::PACKAGE_ID,
            self::TOKEN,
            self::UUID,
            '11435676857',
            1,
            false,
            $error
        ), (string) $error);

        $claim = $pdo->query('SELECT status, uuid FROM gib_trendyol_invoice_claims')->fetch(PDO::FETCH_ASSOC);
        $queue = $pdo->query('SELECT uuid, shipment_package_id, order_number, signed
            FROM gib_trendyol_invoice_queue')->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('completed', $claim['status']);
        $this->assertSame(self::UUID, $claim['uuid']);
        $this->assertSame(self::UUID, $queue['uuid']);
        $this->assertSame('0', (string) $queue['signed']);
    }

    public function testUuidOwnershipCollisionRollsBackEverything(): void
    {
        $pdo = $this->pdo();
        $stmt = $pdo->prepare('INSERT INTO gib_trendyol_invoice_queue
            (uuid, shipment_package_id, order_number, line_count, signed, archived)
            VALUES (?, 999, \'OTHER\', 1, 0, 0)');
        $stmt->execute([self::UUID]);
        $error = null;

        $this->assertFalse(reconcileGibTrendyolInvoiceClaimWithPdo(
            $pdo, self::PACKAGE_ID, self::TOKEN, self::UUID, '11435676857', 1, false, $error
        ));
        $this->assertStringContainsString('baska bir kuyruk', (string) $error);
        $this->assertSame('uncertain', $pdo->query('SELECT status FROM gib_trendyol_invoice_claims')->fetchColumn());
        $this->assertSame(0, (int) $pdo->query(
            'SELECT COUNT(*) FROM gib_trendyol_invoice_queue WHERE shipment_package_id = ' . self::PACKAGE_ID
        )->fetchColumn());
    }

    public function testAutomationOwnedPackageCannotUseManualAdoption(): void
    {
        $pdo = $this->pdo();
        $pdo->exec('INSERT INTO automation_orders (id, shipment_package_id) VALUES (1, ' . self::PACKAGE_ID . ')');
        $error = null;

        $this->assertFalse(reconcileGibTrendyolInvoiceClaimWithPdo(
            $pdo, self::PACKAGE_ID, self::TOKEN, self::UUID, '11435676857', 1, false, $error
        ));
        $this->assertStringContainsString('otomasyon akisina ait', (string) $error);
        $this->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM gib_trendyol_invoice_queue')->fetchColumn());
    }

    public function testExactCompletedAdoptionIsIdempotent(): void
    {
        $pdo = $this->pdo();
        $error = null;
        $this->assertTrue(reconcileGibTrendyolInvoiceClaimWithPdo(
            $pdo, self::PACKAGE_ID, self::TOKEN, self::UUID, '11435676857', 1, true, $error
        ));
        $this->assertTrue(reconcileGibTrendyolInvoiceClaimWithPdo(
            $pdo, self::PACKAGE_ID, self::TOKEN, self::UUID, '11435676857', 1, true, $error
        ));
        $this->assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM gib_trendyol_invoice_queue')->fetchColumn());
    }

    public function testAutomationUnknownOrderIsAdoptedAtomicallyAsUnsignedDraft(): void
    {
        $pdo = $this->pdo();
        $pdo->exec("INSERT INTO automation_orders
            (id, batch_id, shipment_package_id, trendyol_order_number, state, error_message, updated_at)
            VALUES (10, 7, " . self::PACKAGE_ID . ", '11435676857', 'creation_unknown', 'unknown', '2026-07-21 10:00:02')");
        $error = null;

        $this->assertTrue(reconcileGibTrendyolAutomationOrderWithPdo(
            $pdo,
            10,
            self::PACKAGE_ID,
            self::TOKEN,
            self::UUID,
            '11435676857',
            '7631116086',
            1,
            false,
            $error
        ), (string) $error);

        $claim = $pdo->query('SELECT status, uuid FROM gib_trendyol_invoice_claims')->fetch(PDO::FETCH_ASSOC);
        $queue = $pdo->query('SELECT uuid, shipment_package_id, order_number, signed
            FROM gib_trendyol_invoice_queue')->fetch(PDO::FETCH_ASSOC);
        $order = $pdo->query('SELECT state, invoice_uuid, customer_tckn, error_message
            FROM automation_orders WHERE id = 10')->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('completed', $claim['status']);
        $this->assertSame(self::UUID, $claim['uuid']);
        $this->assertSame(self::UUID, $queue['uuid']);
        $this->assertSame('0', (string) $queue['signed']);
        $this->assertSame('invoice_created', $order['state']);
        $this->assertSame(self::UUID, $order['invoice_uuid']);
        $this->assertSame('7631116086', $order['customer_tckn']);
        $this->assertNull($order['error_message']);
    }

    public function testAutomationSignedDraftResumesFromSmsCompletedState(): void
    {
        $pdo = $this->pdo();
        $pdo->exec("INSERT INTO automation_orders
            (id, shipment_package_id, trendyol_order_number, state, updated_at)
            VALUES (11, " . self::PACKAGE_ID . ", '11435676857', 'creation_unknown', '2026-07-21 10:00:02')");
        $error = null;

        $this->assertTrue(reconcileGibTrendyolAutomationOrderWithPdo(
            $pdo,
            11,
            self::PACKAGE_ID,
            self::TOKEN,
            self::UUID,
            '11435676857',
            '7631116086',
            1,
            true,
            $error
        ), (string) $error);

        $this->assertSame('sms_completed', $pdo->query(
            'SELECT state FROM automation_orders WHERE id = 11'
        )->fetchColumn());
        $this->assertSame(1, (int) $pdo->query(
            'SELECT signed FROM gib_trendyol_invoice_queue WHERE shipment_package_id = ' . self::PACKAGE_ID
        )->fetchColumn());
    }

    public function testAutomationAdoptionRollsBackWhenOrderStateChanged(): void
    {
        $pdo = $this->pdo();
        $pdo->exec("INSERT INTO automation_orders
            (id, shipment_package_id, trendyol_order_number, state, updated_at)
            VALUES (12, " . self::PACKAGE_ID . ", '11435676857', 'failed', '2026-07-21 10:00:02')");
        $error = null;

        $this->assertFalse(reconcileGibTrendyolAutomationOrderWithPdo(
            $pdo,
            12,
            self::PACKAGE_ID,
            self::TOKEN,
            self::UUID,
            '11435676857',
            '7631116086',
            1,
            false,
            $error
        ));

        $this->assertStringContainsString('durumu UUID baglamaya uygun degil', (string) $error);
        $this->assertSame('uncertain', $pdo->query('SELECT status FROM gib_trendyol_invoice_claims')->fetchColumn());
        $this->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM gib_trendyol_invoice_queue')->fetchColumn());
        $this->assertNull($pdo->query('SELECT invoice_uuid FROM automation_orders WHERE id = 12')->fetchColumn());
    }
}
