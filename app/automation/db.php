<?php
declare(strict_types=1);

/**
 * Automation module DB layer.
 * Adds automation_* tables on top of the existing trendyol_panel database
 * and exposes helpers for state-machine driven invoice automation.
 */

require_once __DIR__ . '/../crypto.php';

function automationEnsureSchema(PDO $pdo): void
{
    // Neredeyse her helper bunu çağırıyor — DDL'i bağlantı başına bir kez çalıştır.
    static $done = [];
    $connId = spl_object_id($pdo);
    if (isset($done[$connId])) {
        return;
    }
    $done[$connId] = true;

    $pdo->exec('CREATE TABLE IF NOT EXISTS automation_config (
        id TINYINT PRIMARY KEY,
        enabled TINYINT(1) NOT NULL DEFAULT 0,
        bot_token VARCHAR(255) NULL,
        chat_id VARCHAR(255) NULL,
        last_telegram_update_id BIGINT NOT NULL DEFAULT 0,
        polling_hours VARCHAR(64) NOT NULL DEFAULT "9,14,18",
        auto_approve_under_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
        order_statuses VARCHAR(255) NOT NULL DEFAULT "Delivered",
        lookback_days INT NOT NULL DEFAULT 14,
        last_order_check_at TIMESTAMP NULL DEFAULT NULL,
        updated_at TIMESTAMP NULL DEFAULT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

    // Migration: önceki sürümlerde order_statuses + lookback_days kolonu yoksa ekle
    try { $pdo->exec('ALTER TABLE automation_config ADD COLUMN order_statuses VARCHAR(255) NOT NULL DEFAULT "Delivered"'); } catch (PDOException) {}
    try { $pdo->exec('ALTER TABLE automation_config ADD COLUMN lookback_days INT NOT NULL DEFAULT 14'); } catch (PDOException) {}
    // Migration: çoklu chat ID (CSV) 64 karaktere sığmıyor — grup ID'leri 14 karakter
    try { $pdo->exec('ALTER TABLE automation_config MODIFY chat_id VARCHAR(255) NULL'); } catch (PDOException) {}
    try { $pdo->exec('ALTER TABLE automation_config ADD COLUMN last_telegram_poll_at TIMESTAMP NULL DEFAULT NULL'); } catch (PDOException) {}

    // BATCH: bir cron çalışmasında toplanan siparişlerin tek bir SMS ile imzalanması için.
    $pdo->exec('CREATE TABLE IF NOT EXISTS automation_batches (
        id INT PRIMARY KEY AUTO_INCREMENT,
        state VARCHAR(50) NOT NULL DEFAULT "pending_approval",
        sms_operation_id VARCHAR(64) NULL,
        sms_attempts INT NOT NULL DEFAULT 0,
        telegram_message_id BIGINT NULL,
        order_count INT NOT NULL DEFAULT 0,
        success_count INT NOT NULL DEFAULT 0,
        failed_count INT NOT NULL DEFAULT 0,
        error_message TEXT NULL,
        created_at TIMESTAMP NULL DEFAULT NULL,
        updated_at TIMESTAMP NULL DEFAULT NULL,
        INDEX idx_state (state),
        INDEX idx_tg_msg (telegram_message_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

    $pdo->exec('CREATE TABLE IF NOT EXISTS automation_orders (
        id INT PRIMARY KEY AUTO_INCREMENT,
        batch_id INT NULL,
        trendyol_order_number VARCHAR(64) NOT NULL,
        shipment_package_id BIGINT NULL,
        customer_name VARCHAR(255) NULL,
        customer_tckn VARCHAR(20) NULL,
        total_amount DECIMAL(12,2) NULL,
        currency VARCHAR(10) NOT NULL DEFAULT "TRY",
        order_data_json LONGTEXT NULL,
        state VARCHAR(50) NOT NULL DEFAULT "pending_approval",
        invoice_uuid VARCHAR(64) NULL,
        invoice_number VARCHAR(64) NULL,
        sms_operation_id VARCHAR(64) NULL,
        sms_attempts INT NOT NULL DEFAULT 0,
        pdf_path VARCHAR(1024) NULL,
        telegram_message_id BIGINT NULL,
        error_message TEXT NULL,
        retry_count INT NOT NULL DEFAULT 0,
        created_at TIMESTAMP NULL DEFAULT NULL,
        updated_at TIMESTAMP NULL DEFAULT NULL,
        UNIQUE KEY uniq_pkg (shipment_package_id),
        INDEX idx_state (state),
        INDEX idx_batch (batch_id),
        INDEX idx_telegram_msg (telegram_message_id),
        INDEX idx_order_no (trendyol_order_number)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

    // Migration: önceki sürümlerde batch_id kolonu yoksa ekle
    try {
        $pdo->exec('ALTER TABLE automation_orders ADD COLUMN batch_id INT NULL');
        $pdo->exec('ALTER TABLE automation_orders ADD INDEX idx_batch (batch_id)');
    } catch (PDOException) {
        // already exists
    }

    $pdo->exec('CREATE TABLE IF NOT EXISTS automation_log (
        id INT PRIMARY KEY AUTO_INCREMENT,
        order_id INT NULL,
        batch_id INT NULL,
        from_state VARCHAR(50) NULL,
        to_state VARCHAR(50) NULL,
        level VARCHAR(20) NOT NULL DEFAULT "info",
        message TEXT NULL,
        created_at TIMESTAMP NULL DEFAULT NULL,
        INDEX idx_order (order_id),
        INDEX idx_batch (batch_id),
        INDEX idx_created (created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

    try {
        $pdo->exec('ALTER TABLE automation_log ADD COLUMN batch_id INT NULL');
        $pdo->exec('ALTER TABLE automation_log ADD INDEX idx_batch (batch_id)');
    } catch (PDOException) {
        // already exists
    }
}

function automationLoadConfig(PDO $pdo): array
{
    automationEnsureSchema($pdo);
    $row = $pdo->query('SELECT * FROM automation_config WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return [
            'enabled' => false,
            'bot_token' => '',
            'chat_id' => '',
            'last_telegram_update_id' => 0,
            'polling_hours' => '9,14,18',
            'auto_approve_under_amount' => 0.0,
            'order_statuses' => 'Delivered',
            'lookback_days' => 14,
            'last_order_check_at' => null,
            'last_telegram_poll_at' => null,
        ];
    }
    return [
        'enabled' => (bool) $row['enabled'],
        'bot_token' => appDecryptSecretValue($row['bot_token'] ?? ''),
        'chat_id' => (string) ($row['chat_id'] ?? ''),
        'last_telegram_update_id' => (int) ($row['last_telegram_update_id'] ?? 0),
        'polling_hours' => (string) ($row['polling_hours'] ?? '9,14,18'),
        'auto_approve_under_amount' => (float) ($row['auto_approve_under_amount'] ?? 0),
        'order_statuses' => (string) ($row['order_statuses'] ?? 'Delivered'),
        'lookback_days' => (int) ($row['lookback_days'] ?? 14),
        'last_order_check_at' => $row['last_order_check_at'] ?? null,
        'last_telegram_poll_at' => $row['last_telegram_poll_at'] ?? null,
    ];
}

function automationSaveConfig(PDO $pdo, array $data): bool
{
    automationEnsureSchema($pdo);
    $stmt = $pdo->prepare('INSERT INTO automation_config
        (id, enabled, bot_token, chat_id, last_telegram_update_id, polling_hours, auto_approve_under_amount, order_statuses, lookback_days, last_order_check_at, last_telegram_poll_at, updated_at)
        VALUES (1, :enabled, :bot_token, :chat_id, :last_update, :hours, :auto_amt, :statuses, :lookback, :last_check, :last_tg, :updated)
        ON DUPLICATE KEY UPDATE
            enabled = VALUES(enabled),
            bot_token = VALUES(bot_token),
            chat_id = VALUES(chat_id),
            last_telegram_update_id = VALUES(last_telegram_update_id),
            polling_hours = VALUES(polling_hours),
            auto_approve_under_amount = VALUES(auto_approve_under_amount),
            order_statuses = VALUES(order_statuses),
            lookback_days = VALUES(lookback_days),
            last_order_check_at = VALUES(last_order_check_at),
            last_telegram_poll_at = VALUES(last_telegram_poll_at),
            updated_at = VALUES(updated_at)');
    return $stmt->execute([
        ':enabled' => !empty($data['enabled']) ? 1 : 0,
        ':bot_token' => appEncryptSecretValue((string) ($data['bot_token'] ?? '')),
        ':chat_id' => (string) ($data['chat_id'] ?? ''),
        ':last_update' => (int) ($data['last_telegram_update_id'] ?? 0),
        ':hours' => (string) ($data['polling_hours'] ?? '9,14,18'),
        ':auto_amt' => (float) ($data['auto_approve_under_amount'] ?? 0),
        ':statuses' => (string) ($data['order_statuses'] ?? 'Delivered'),
        ':lookback' => (int) ($data['lookback_days'] ?? 14),
        ':last_check' => $data['last_order_check_at'] ?? null,
        ':last_tg' => $data['last_telegram_poll_at'] ?? null,
        ':updated' => (new DateTimeImmutable())->format('Y-m-d H:i:s'),
    ]);
}

function automationUpdateLastUpdateId(PDO $pdo, int $updateId): void
{
    automationEnsureSchema($pdo);
    $pdo->prepare('UPDATE automation_config SET last_telegram_update_id = :uid, updated_at = :u WHERE id = 1')
        ->execute([
            ':uid' => $updateId,
            ':u' => (new DateTimeImmutable())->format('Y-m-d H:i:s'),
        ]);
}

function automationMarkOrderCheck(PDO $pdo): void
{
    automationEnsureSchema($pdo);
    $pdo->prepare('UPDATE automation_config SET last_order_check_at = :t WHERE id = 1')
        ->execute([':t' => (new DateTimeImmutable())->format('Y-m-d H:i:s')]);
}

function automationMarkTelegramPoll(PDO $pdo): void
{
    automationEnsureSchema($pdo);
    $pdo->prepare('UPDATE automation_config SET last_telegram_poll_at = :t, updated_at = :t WHERE id = 1')
        ->execute([':t' => (new DateTimeImmutable())->format('Y-m-d H:i:s')]);
}

function automationFindOrderByPackageId(PDO $pdo, int $packageId): ?array
{
    automationEnsureSchema($pdo);
    $stmt = $pdo->prepare('SELECT * FROM automation_orders WHERE shipment_package_id = :pid LIMIT 1');
    $stmt->execute([':pid' => $packageId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function automationFindOrderById(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM automation_orders WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function automationFindOrderByMessageId(PDO $pdo, int $messageId): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM automation_orders WHERE telegram_message_id = :mid LIMIT 1');
    $stmt->execute([':mid' => $messageId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function automationFindWaitingSmsOrder(PDO $pdo): ?array
{
    $stmt = $pdo->query('SELECT * FROM automation_orders WHERE state = "waiting_sms_code" ORDER BY updated_at DESC LIMIT 1');
    $row = $stmt ? $stmt->fetch(PDO::FETCH_ASSOC) : null;
    return $row ?: null;
}

function automationInsertOrder(PDO $pdo, array $data): int
{
    automationEnsureSchema($pdo);
    $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');
    $stmt = $pdo->prepare('INSERT INTO automation_orders
        (trendyol_order_number, shipment_package_id, customer_name, customer_tckn, total_amount, currency, order_data_json, state, created_at, updated_at)
        VALUES (:ono, :pid, :cname, :tckn, :total, :cur, :data, :state, :c, :u)');
    $stmt->execute([
        ':ono' => (string) ($data['trendyol_order_number'] ?? ''),
        ':pid' => $data['shipment_package_id'] ?? null,
        ':cname' => (string) ($data['customer_name'] ?? ''),
        ':tckn' => (string) ($data['customer_tckn'] ?? ''),
        ':total' => $data['total_amount'] ?? null,
        ':cur' => (string) ($data['currency'] ?? 'TRY'),
        ':data' => $data['order_data_json'] ?? null,
        ':state' => (string) ($data['state'] ?? 'pending_approval'),
        ':c' => $now,
        ':u' => $now,
    ]);
    return (int) $pdo->lastInsertId();
}

function automationUpdateOrder(PDO $pdo, int $id, array $fields): bool
{
    if (!$fields) {
        return false;
    }
    $allowed = ['state','invoice_uuid','invoice_number','sms_operation_id','sms_attempts',
                'pdf_path','telegram_message_id','error_message','retry_count','customer_tckn','batch_id'];
    $sets = [];
    $params = [':id' => $id, ':u' => (new DateTimeImmutable())->format('Y-m-d H:i:s')];
    foreach ($fields as $k => $v) {
        if (!in_array($k, $allowed, true)) continue;
        $sets[] = "$k = :$k";
        $params[":$k"] = $v;
    }
    if (!$sets) return false;
    $sql = 'UPDATE automation_orders SET ' . implode(', ', $sets) . ', updated_at = :u WHERE id = :id';
    return $pdo->prepare($sql)->execute($params);
}

/**
 * Atomic compare-and-swap for state-machine rows.
 *
 * The old transition helpers updated by id only, so two workers that had both
 * read the same stale state could each perform the external side effect and then
 * overwrite one another. This helper makes the expected from-state part of the
 * UPDATE itself. Extra fields (UUID/OID/error) are persisted in that same write.
 */
function automationCompareAndSwapState(
    PDO $pdo,
    string $entity,
    int $id,
    string $fromState,
    string $toState,
    array $fields = []
): bool {
    [$table, $allowed] = match ($entity) {
        'order' => ['automation_orders', [
            'invoice_uuid','invoice_number','sms_operation_id','sms_attempts','pdf_path',
            'telegram_message_id','error_message','retry_count','customer_tckn','batch_id',
        ]],
        'batch' => ['automation_batches', [
            'sms_operation_id','sms_attempts','telegram_message_id','order_count',
            'success_count','failed_count','error_message',
        ]],
        default => throw new InvalidArgumentException('Gecersiz otomasyon state entity: ' . $entity),
    };

    $sets = ['state = :to_state', 'updated_at = :updated_at'];
    $params = [
        ':id' => $id,
        ':from_state' => $fromState,
        ':to_state' => $toState,
        ':updated_at' => (new DateTimeImmutable())->format('Y-m-d H:i:s'),
    ];
    foreach ($fields as $field => $value) {
        if ($field === 'state' || !in_array($field, $allowed, true)) {
            continue;
        }
        $sets[] = "{$field} = :field_{$field}";
        $params[":field_{$field}"] = $value;
    }

    $stmt = $pdo->prepare(
        "UPDATE {$table} SET " . implode(', ', $sets) . ' WHERE id = :id AND state = :from_state'
    );
    $stmt->execute($params);
    if ($stmt->rowCount() === 1) {
        return true;
    }

    // MySQL changed-row semantics can report 0 for an intentional same-state
    // transition whose values already match. It is still valid if the row remains
    // in that expected state; stale transitions to a different state stay false.
    if ($fromState === $toState) {
        $check = $pdo->prepare("SELECT 1 FROM {$table} WHERE id = :id AND state = :state LIMIT 1");
        $check->execute([':id' => $id, ':state' => $fromState]);
        return (bool) $check->fetchColumn();
    }
    return false;
}

function automationTransitionOrderIfState(
    PDO $pdo,
    int $orderId,
    string $fromState,
    string $toState,
    ?string $message = null,
    string $level = 'info',
    array $fields = []
): bool
{
    if (!automationCompareAndSwapState($pdo, 'order', $orderId, $fromState, $toState, $fields)) {
        return false;
    }
    try {
        automationLog($pdo, $orderId, $fromState, $toState, $message, $level);
    } catch (Throwable $e) {
        // The state/UUID CAS is the durable safety record. A transient audit-log
        // failure must not make callers believe that the state claim failed and
        // repeat an external side effect.
        error_log('automation order transition log failed: ' . $e->getMessage());
    }
    return true;
}

function automationTransitionOrder(
    PDO $pdo,
    int $orderId,
    string $fromState,
    string $toState,
    ?string $message = null,
    string $level = 'info'
): void {
    automationUpdateOrder($pdo, $orderId, ['state' => $toState]);
    automationLog($pdo, $orderId, $fromState, $toState, $message, $level);
}

function automationLog(PDO $pdo, ?int $orderId, ?string $fromState, ?string $toState, ?string $message = null, string $level = 'info'): void
{
    automationEnsureSchema($pdo);
    $stmt = $pdo->prepare('INSERT INTO automation_log (order_id, from_state, to_state, level, message, created_at)
        VALUES (:oid, :fs, :ts, :lv, :msg, :c)');
    $stmt->execute([
        ':oid' => $orderId,
        ':fs' => $fromState,
        ':ts' => $toState,
        ':lv' => $level,
        ':msg' => $message,
        ':c' => (new DateTimeImmutable())->format('Y-m-d H:i:s'),
    ]);
}

function automationListRecentOrders(
    PDO $pdo,
    int $limit = 50,
    ?string $stateFilter = null,
    string $search = '',
    ?string $attention = null
): array {
    automationEnsureSchema($pdo);
    $sql = 'SELECT * FROM automation_orders WHERE 1=1';
    $params = [];
    if ($stateFilter !== null && $stateFilter !== '') {
        $sql .= ' AND state = :s';
        $params[':s'] = $stateFilter;
    }
    if ($attention === 'post_invoice') {
        $sql .= " AND state = 'verified' AND error_message LIKE :attn";
        $params[':attn'] = 'Trendyol paket durumu:%';
    }
    $search = trim($search);
    if ($search !== '') {
        $sql .= ' AND (
            trendyol_order_number LIKE :q1
            OR CAST(shipment_package_id AS CHAR) LIKE :q2
            OR IFNULL(invoice_uuid, \'\') LIKE :q3
            OR IFNULL(customer_name, \'\') LIKE :q4
        )';
        $like = '%' . $search . '%';
        $params[':q1'] = $like;
        $params[':q2'] = $like;
        $params[':q3'] = $like;
        $params[':q4'] = $like;
    }
    $sql .= ' ORDER BY id DESC LIMIT ' . max(1, min(500, $limit));
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

function automationCountWaitingSmsBatches(PDO $pdo): int
{
    automationEnsureSchema($pdo);
    $value = $pdo->query("SELECT COUNT(*) FROM automation_batches WHERE state = 'waiting_sms_code'")->fetchColumn();
    return (int) $value;
}

function automationCountPostInvoiceAlerts(PDO $pdo): int
{
    automationEnsureSchema($pdo);
    $stmt = $pdo->query("SELECT COUNT(*) FROM automation_orders
        WHERE state = 'verified' AND error_message LIKE 'Trendyol paket durumu:%'");
    return $stmt ? (int) $stmt->fetchColumn() : 0;
}

/**
 * @return array{
 *   signed_count:int, signed_amount:float,
 *   uploaded_count:int,
 *   unknown_open:int, needs_review_open:int, failed_open:int,
 *   waiting_sms_batches:int
 * }
 */
function automationPeriodSummary(PDO $pdo, string $fromYmd, string $toYmd): array
{
    automationEnsureSchema($pdo);
    $from = $fromYmd . ' 00:00:00';
    $to = $toYmd . ' 23:59:59';
    $signed = $pdo->prepare("SELECT COUNT(*) AS c, COALESCE(SUM(total_amount), 0) AS amt
        FROM automation_orders
        WHERE invoice_uuid IS NOT NULL AND invoice_uuid <> ''
          AND state IN ('sms_completed','downloading','downloaded','uploading_trendyol','uploaded_trendyol','verified')
          AND updated_at BETWEEN :f AND :t");
    $signed->execute([':f' => $from, ':t' => $to]);
    $signedRow = $signed->fetch(PDO::FETCH_ASSOC) ?: ['c' => 0, 'amt' => 0];
    $uploaded = $pdo->prepare("SELECT COUNT(*) FROM automation_orders
        WHERE state = 'verified' AND updated_at BETWEEN :f AND :t");
    $uploaded->execute([':f' => $from, ':t' => $to]);
    $unknown = (int) $pdo->query("SELECT COUNT(*) FROM automation_orders WHERE state = 'creation_unknown'")->fetchColumn();
    $review = (int) $pdo->query("SELECT COUNT(*) FROM automation_orders WHERE state = 'needs_review'")->fetchColumn();
    $failed = (int) $pdo->query("SELECT COUNT(*) FROM automation_orders WHERE state = 'failed'")->fetchColumn();
    return [
        'signed_count' => (int) ($signedRow['c'] ?? 0),
        'signed_amount' => (float) ($signedRow['amt'] ?? 0),
        'uploaded_count' => (int) ($uploaded->fetchColumn() ?: 0),
        'unknown_open' => $unknown,
        'needs_review_open' => $review,
        'failed_open' => $failed,
        'waiting_sms_batches' => automationCountWaitingSmsBatches($pdo),
        'from' => $fromYmd,
        'to' => $toYmd,
    ];
}

function automationListLogs(PDO $pdo, int $orderId, int $limit = 100): array
{
    automationEnsureSchema($pdo);
    $stmt = $pdo->prepare('SELECT * FROM automation_log WHERE order_id = :oid ORDER BY id DESC LIMIT ' . max(1, min(500, $limit)));
    $stmt->execute([':oid' => $orderId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

function automationCountByState(PDO $pdo): array
{
    automationEnsureSchema($pdo);
    $rows = $pdo->query('SELECT state, COUNT(*) AS c FROM automation_orders GROUP BY state')->fetchAll(PDO::FETCH_ASSOC) ?: [];
    $out = [];
    foreach ($rows as $r) {
        $out[$r['state']] = (int) $r['c'];
    }
    return $out;
}

// ========================================================================
// BATCH HELPERS — toplu işlem akışı (tek SMS ile N fatura)
// ========================================================================

function automationCreateBatch(PDO $pdo, int $orderCount): int
{
    automationEnsureSchema($pdo);
    $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');
    $stmt = $pdo->prepare('INSERT INTO automation_batches (state, order_count, created_at, updated_at)
        VALUES ("pending_approval", :oc, :c, :u)');
    $stmt->execute([':oc' => $orderCount, ':c' => $now, ':u' => $now]);
    return (int) $pdo->lastInsertId();
}

function automationFindBatchById(PDO $pdo, int $batchId): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM automation_batches WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $batchId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function automationFindBatchByMessageId(PDO $pdo, int $messageId): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM automation_batches WHERE telegram_message_id = :mid LIMIT 1');
    $stmt->execute([':mid' => $messageId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function automationFindWaitingSmsBatch(PDO $pdo): ?array
{
    $stmt = $pdo->query('SELECT * FROM automation_batches WHERE state = "waiting_sms_code" ORDER BY updated_at DESC LIMIT 1');
    $row = $stmt ? $stmt->fetch(PDO::FETCH_ASSOC) : null;
    return $row ?: null;
}

function automationUpdateBatch(PDO $pdo, int $batchId, array $fields): bool
{
    if (!$fields) return false;
    $allowed = ['state','sms_operation_id','sms_attempts','telegram_message_id',
                'order_count','success_count','failed_count','error_message'];
    $sets = [];
    $params = [':id' => $batchId, ':u' => (new DateTimeImmutable())->format('Y-m-d H:i:s')];
    foreach ($fields as $k => $v) {
        if (!in_array($k, $allowed, true)) continue;
        $sets[] = "$k = :$k";
        $params[":$k"] = $v;
    }
    if (!$sets) return false;
    $sql = 'UPDATE automation_batches SET ' . implode(', ', $sets) . ', updated_at = :u WHERE id = :id';
    return $pdo->prepare($sql)->execute($params);
}

function automationTransitionBatchIfState(
    PDO $pdo,
    int $batchId,
    string $fromState,
    string $toState,
    ?string $message = null,
    string $level = 'info',
    array $fields = []
): bool
{
    if (!automationCompareAndSwapState($pdo, 'batch', $batchId, $fromState, $toState, $fields)) {
        return false;
    }
    try {
        automationLogBatch($pdo, $batchId, $fromState, $toState, $message, $level);
    } catch (Throwable $e) {
        error_log('automation batch transition log failed: ' . $e->getMessage());
    }
    return true;
}

function automationTransitionBatch(
    PDO $pdo,
    int $batchId,
    string $fromState,
    string $toState,
    ?string $message = null,
    string $level = 'info'
): void {
    automationUpdateBatch($pdo, $batchId, ['state' => $toState]);
    automationLogBatch($pdo, $batchId, $fromState, $toState, $message, $level);
}

function automationLogBatch(PDO $pdo, int $batchId, ?string $fromState, ?string $toState, ?string $message, string $level = 'info'): void
{
    automationEnsureSchema($pdo);
    $stmt = $pdo->prepare('INSERT INTO automation_log (batch_id, from_state, to_state, level, message, created_at)
        VALUES (:bid, :fs, :ts, :lv, :msg, :c)');
    $stmt->execute([
        ':bid' => $batchId,
        ':fs' => $fromState,
        ':ts' => $toState,
        ':lv' => $level,
        ':msg' => $message,
        ':c' => (new DateTimeImmutable())->format('Y-m-d H:i:s'),
    ]);
}

function automationGetBatchOrders(PDO $pdo, int $batchId): array
{
    $stmt = $pdo->prepare('SELECT * FROM automation_orders WHERE batch_id = :bid ORDER BY id');
    $stmt->execute([':bid' => $batchId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

/**
 * Remove one still-pending order from a still-pending batch. Remaining orders
 * stay in the batch and can still be approved with "Hepsini Kes".
 *
 * @return array{remaining:int,batch_id:?int,batch_closed:bool}
 */
function automationExcludePendingOrderFromBatch(PDO $pdo, int $orderId, string $reason): array
{
    $order = automationFindOrderById($pdo, $orderId);
    if (!$order) {
        throw new RuntimeException('Sipariş bulunamadı.');
    }
    if (($order['state'] ?? '') !== 'pending_approval') {
        throw new RuntimeException(
            'Yalnız onay bekleyen siparişler batch’ten çıkarılabilir. Mevcut durum: '
            . (string) ($order['state'] ?? '?')
        );
    }
    $batchId = (int) ($order['batch_id'] ?? 0);
    $batch = $batchId > 0 ? automationFindBatchById($pdo, $batchId) : null;
    if ($batch && ($batch['state'] ?? '') !== 'pending_approval') {
        throw new RuntimeException(
            'Batch zaten işleniyor veya tamamlandı; sipariş çıkarılamaz. Batch durumu: '
            . (string) $batch['state']
        );
    }
    $note = trim($reason) !== '' ? $reason : 'Operatör batch’ten çıkardı.';
    if (!automationTransitionOrderIfState($pdo, $orderId, 'pending_approval', 'rejected', $note, 'warning', [
        'error_message' => $note,
    ])) {
        throw new RuntimeException('Sipariş durumu değişti; çıkarma uygulanmadı.');
    }
    $remaining = 0;
    $batchClosed = false;
    if ($batchId > 0) {
        $remainStmt = $pdo->prepare("SELECT COUNT(*) FROM automation_orders
            WHERE batch_id = :bid AND state = 'pending_approval'");
        $remainStmt->execute([':bid' => $batchId]);
        $remaining = (int) $remainStmt->fetchColumn();
        automationUpdateBatch($pdo, $batchId, ['order_count' => $remaining]);
        if ($remaining === 0 && $batch) {
            automationTransitionBatchIfState(
                $pdo,
                $batchId,
                'pending_approval',
                'rejected',
                'Son bekleyen sipariş çıkarıldı; batch kapatıldı.'
            );
            $batchClosed = true;
        } else {
            try {
                automationLogBatch($pdo, $batchId, 'pending_approval', 'pending_approval',
                    'Sipariş #' . $orderId . ' batch’ten çıkarıldı. Kalan: ' . $remaining);
            } catch (Throwable $e) {
                error_log('automation exclude log failed: ' . $e->getMessage());
            }
        }
    }
    return ['remaining' => $remaining, 'batch_id' => $batchId > 0 ? $batchId : null, 'batch_closed' => $batchClosed];
}

function automationListRecentBatches(PDO $pdo, int $limit = 50): array
{
    automationEnsureSchema($pdo);
    $stmt = $pdo->prepare('SELECT * FROM automation_batches ORDER BY id DESC LIMIT ' . max(1, min(500, $limit)));
    $stmt->execute();
    return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

// ========================================================================
// EŞZAMANLILIK KİLİDİ + ÇÖKME LOGU
// ========================================================================

const AUTOMATION_POLL_LOCK_NAME = 'fatura_automation_poll';
const AUTOMATION_ORDER_FETCH_LOCK_NAME = 'fatura_automation_order_fetch';

/**
 * MySQL named locks are server-wide rather than database-scoped. Include the
 * selected database in a bounded hash so separate installations sharing one
 * MySQL server do not block each other.
 */
function automationScopedLockName(PDO $pdo, string $prefix): string
{
    $database = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
    $scope = $database !== '' ? $database : 'default';
    return substr($prefix . '_' . hash('sha256', $scope), 0, 64);
}

/**
 * MySQL advisory lock: cron ile dashboard manuel tetiklemesinin (veya geciken
 * bir önceki cron'un) üst üste binmesini engeller. Kilit bağlantıya bağlıdır;
 * süreç ölürse MySQL kilidi otomatik bırakır (crash-safe).
 */
function automationAcquireLock(PDO $pdo, int $waitSeconds = 5): bool
{
    try {
        $stmt = $pdo->prepare('SELECT GET_LOCK(:name, :w)');
        $stmt->execute([
            ':name' => automationScopedLockName($pdo, AUTOMATION_POLL_LOCK_NAME),
            ':w' => $waitSeconds,
        ]);
        return (int) $stmt->fetchColumn() === 1;
    } catch (Throwable) {
        return false;
    }
}

function automationReleaseLock(PDO $pdo): bool
{
    try {
        $stmt = $pdo->prepare('SELECT RELEASE_LOCK(:name)');
        $stmt->execute([':name' => automationScopedLockName($pdo, AUTOMATION_POLL_LOCK_NAME)]);
        return (int) $stmt->fetchColumn() === 1;
    } catch (Throwable) {
        // bağlantı zaten kopmuşsa MySQL kilidi kendisi bırakır
        return false;
    }
}

function automationAcquireOrderFetchLock(PDO $pdo, int $waitSeconds = 5): bool
{
    try {
        $stmt = $pdo->prepare('SELECT GET_LOCK(:name, :w)');
        $stmt->execute([
            ':name' => automationScopedLockName($pdo, AUTOMATION_ORDER_FETCH_LOCK_NAME),
            ':w' => $waitSeconds,
        ]);
        return (int) $stmt->fetchColumn() === 1;
    } catch (Throwable) {
        return false;
    }
}

function automationReleaseOrderFetchLock(PDO $pdo): bool
{
    try {
        $stmt = $pdo->prepare('SELECT RELEASE_LOCK(:name)');
        $stmt->execute([':name' => automationScopedLockName($pdo, AUTOMATION_ORDER_FETCH_LOCK_NAME)]);
        return (int) $stmt->fetchColumn() === 1;
    } catch (Throwable) {
        // Connection loss releases MySQL advisory locks automatically.
        return false;
    }
}

/**
 * Cron'da yakalanmamış hata: dosyaya + automation_log'a yaz, Telegram'a bildir.
 * Hepsi best-effort — loglama asla yeni bir çökme üretmemeli.
 */
function automationLogCrash(array $dbConfig, string $context, Throwable $e): void
{
    $line = sprintf(
        "[%s] %s: %s (%s) @ %s:%d\n%s\n",
        (new DateTimeImmutable())->format('Y-m-d H:i:s'),
        $context,
        $e->getMessage(),
        get_class($e),
        $e->getFile(),
        $e->getLine(),
        $e->getTraceAsString()
    );

    // 1) Dosya logu — DB tamamen çökse bile iz kalsın
    // app/storage git'te izlenmiyor; taze deploy'da dizin olmayabilir.
    $logFile = __DIR__ . '/../storage/automation_error.log';
    $logDir = dirname($logFile);
    if (!is_dir($logDir)) {
        @mkdir($logDir, 0775, true);
    }
    @file_put_contents($logFile, $line, FILE_APPEND | LOCK_EX);
    @error_log('[fatura-automation] ' . $context . ': ' . $e->getMessage());

    // 2) automation_log tablosu + 3) Telegram bildirimi
    try {
        $pdoErr = null;
        $pdo = getTrendyolPdo($dbConfig, $pdoErr);
        if (!$pdo) {
            return;
        }
        automationLog($pdo, null, null, null,
            $context . ' ÇÖKME: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine(),
            'error');

        $auto = automationLoadConfig($pdo);
        if (!empty($auto['bot_token']) && !empty($auto['chat_id']) && function_exists('telegramBroadcastMessage')) {
            $tgErr = null;
            telegramBroadcastMessage(
                $auto['bot_token'],
                $auto['chat_id'],
                "🛑 <b>Otomasyon hatası</b> ({$context})\n" . htmlspecialchars($e->getMessage())
                    . "\n\n<i>Detay: app/storage/automation_error.log</i>",
                null,
                $tgErr
            );
        }
    } catch (Throwable) {
        // loglama sırasında ikinci bir hata yutulur — dosya logu zaten yazıldı
    }
}
