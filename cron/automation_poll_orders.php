<?php
/**
 * Trendyol sipariş polling cron — batch modeli.
 *
 * İki şekilde çağrılır:
 *   1. CLI cron job: php cron/automation_poll_orders.php [--force]
 *   2. Web action handler: runAutomationPollOrders(true, $dbConfig, $config)
 *
 * GÜVENLİK: Bu dosyaya doğrudan HTTP erişim engellidir (.htaccess'te cron/ blokeli).
 * Defense-in-depth olarak PHP_SAPI check + internal invoke flag de var.
 */
declare(strict_types=1);

// Defense-in-depth: web context'inde doğrudan çağrılamasın.
// CLI dışından sadece action handler require_once etmiş olabilir (function definition için).
if (PHP_SAPI !== 'cli' && !defined('AUTOMATION_INTERNAL_INVOKE')) {
    // Bu dosya require_once ile yüklenebilir (function tanımı için), ama
    // request bağlamında URL'den direkt çağrılırsa engelle.
    if (basename($_SERVER['SCRIPT_NAME'] ?? '') === basename(__FILE__)) {
        http_response_code(403);
        exit('Forbidden.');
    }
}

require_once __DIR__ . '/../app/bootstrap.php';
require_once __DIR__ . '/../app/automation/db.php';
require_once __DIR__ . '/../app/automation/telegram.php';
require_once __DIR__ . '/../app/automation/state_machine.php';
require_once __DIR__ . '/../app/automation/trendyol.php';

function runAutomationPollOrders(bool $forceRun, array $dbConfig, array $config): string
{
    $pdoErr = null;
    $pdo = getTrendyolPdo($dbConfig, $pdoErr);
    if (!$pdo) {
        return "[poll_orders] DB hatası: $pdoErr\n";
    }

    // Every order poll takes locks in one direction: order-fetch -> state-machine.
    // This prevents duplicate cursor scans without blocking Telegram/SMS polling
    // during the network traversal itself.
    $fetchLockHeld = false;
    $pollLockHeld = false;
    if (!automationAcquireOrderFetchLock($pdo, 5)) {
        return "[poll_orders] Başka bir sipariş stream taraması çalışıyor; bu tur atlandı.\n";
    }
    $fetchLockHeld = true;
    if (!automationAcquireLock($pdo, 5)) {
        automationReleaseOrderFetchLock($pdo);
        return "[poll_orders] Başka bir otomasyon işlemi çalışıyor (kilit alınamadı), bu tur atlandı.\n";
    }
    $pollLockHeld = true;
    try {
        return runAutomationPollOrdersLocked(
            $forceRun,
            $pdo,
            $dbConfig,
            $config,
            $pollLockHeld
        );
    } catch (Throwable $e) {
        // Yakalanmamış hata artık sessizce kaybolmaz: dosya + DB + Telegram.
        automationLogCrash($dbConfig, 'poll_orders', $e);
        return '[poll_orders] KRİTİK HATA: ' . $e->getMessage() . " (detay: app/storage/automation_error.log)\n";
    } finally {
        if ($pollLockHeld) {
            automationReleaseLock($pdo);
        }
        if ($fetchLockHeld) {
            automationReleaseOrderFetchLock($pdo);
        }
    }
}

function runAutomationPollOrdersLocked(
    bool $forceRun,
    PDO $pdo,
    array $dbConfig,
    array $config,
    bool &$pollLockHeld
): string
{
    $out = '';
    $log = function (string $msg) use (&$out): void {
        $out .= '[poll_orders] ' . $msg . "\n";
    };

    $auto = automationLoadConfig($pdo);
    if (empty($auto['enabled'])) {
        return "[poll_orders] Otomasyon kapalı.\n";
    }
    if (empty($auto['bot_token']) || empty($auto['chat_id'])) {
        return "[poll_orders] Bot ayarı yok.\n";
    }

    // Ölü süreçten kalan sıkışmış batch'leri temizle (kilit altındayız — güvenli).
    automationRecoverStuckBatches($pdo, $auto, $log);

    // GIB can accept createDraft without returning its UUID, then expose the
    // draft after the original request's visibility window. Reconcile a small
    // number of those records read-only before fetching new Trendyol orders.
    $reconciliation = automationReconcileUnknownOrders($pdo, $dbConfig, $config, 3, $log);
    if ($reconciliation['reconciled'] > 0 || $reconciliation['pending'] > 0) {
        $log('Gecikmeli GIB uzlastirma: '
            . $reconciliation['reconciled'] . ' tamamlandi, '
            . $reconciliation['pending'] . ' bekliyor.');
    }

    $nowHour = (int) (new DateTime('now', new DateTimeZone('Europe/Istanbul')))->format('G');
    $hours = array_map('intval', array_filter(array_map('trim', explode(',', $auto['polling_hours'] ?? '9,14,18')), 'strlen'));
    if (!$forceRun && !in_array($nowHour, $hours, true)) {
        return "[poll_orders] Saat $nowHour, polling saatlerinde değil (" . implode(',', $hours) . ").\n";
    }

    // Cursor stream tek sorguda en fazla 14 günlük lastModified aralığı kabul eder.
    // Eski DB kayıtlarında 60 gibi bir değer kalsa bile çalışma anında güvenle sınırla.
    $lookbackDays = automationClampTrendyolLookbackDays($auto['lookback_days'] ?? 14);
    $orderStatuses = implode(',', automationNormalizeTrendyolInvoiceStatuses($auto['order_statuses'] ?? 'Delivered'));
    $log("Filter: status={$orderStatuses}, lookback={$lookbackDays}gün");

    // The outer order-fetch lock remains held for the whole function. Release
    // only the state-machine lock while the potentially long stream runs.
    if (!automationReleaseLock($pdo)) {
        return $out . "[poll_orders] Otomasyon kilidi stream öncesi bırakılamadı; bu tur güvenle durduruldu.\n";
    }
    $pollLockHeld = false;

    // Stream lastModifiedStartDate/EndDate use standard Unix milliseconds (not
    // the legacy orderDate GMT+3 wall-clock scalar used by the classic endpoint).
    $nowMs = (int) (microtime(true) * 1000);
    $startMs = $nowMs - ($lookbackDays * 24 * 3600 * 1000);
    $fetchErr = null;
    $resp = automationFetchTrendyolOrderStream([
        'lastModifiedStartDate' => $startMs,
        'lastModifiedEndDate' => $nowMs,
        'size' => 200,
    ], $config, $fetchErr, dbConfig: $dbConfig);

    if (!$resp) {
        return $out . "[poll_orders] Trendyol fetch hatası: $fetchErr\n";
    }
    if (!automationAcquireLock($pdo, 60)) {
        return $out . "[poll_orders] Stream tamamlandı fakat otomasyon kilidi yeniden alınamadı; veriler değiştirilmedi.\n";
    }
    $pollLockHeld = true;

    // Configuration may have changed while the state-machine lock was free.
    // Re-read it before mutating orders, creating batches or sending messages.
    $auto = automationLoadConfig($pdo);
    if (empty($auto['enabled'])) {
        return $out . "[poll_orders] Stream sırasında otomasyon kapatıldı; veriler değiştirilmedi.\n";
    }
    if (empty($auto['bot_token']) || empty($auto['chat_id'])) {
        return $out . "[poll_orders] Stream sırasında bot ayarları kaldırıldı; veriler değiştirilmedi.\n";
    }
    $orders = $resp['content'] ?? [];
    $pagesFetched = (int) ($resp['pagesFetched'] ?? 1);
    $pageDuplicates = (int) ($resp['duplicatesSkipped'] ?? 0);
    $log("Trendyol stream'den " . count($orders) . " paket geldi ({$pagesFetched} istek, akışlar arası tekrar: {$pageDuplicates}).");

    $newOrderIds = [];
    $reviewOrderIds = [];
    $skipped = 0;
    $skippedForeign = 0;
    $postInvoiceAlerts = 0;
    $allowedPackageStatuses = array_fill_keys(
        automationNormalizeTrendyolInvoiceStatuses($auto['order_statuses'] ?? 'Delivered'),
        true
    );
    foreach ($orders as $order) {
        $packageStatus = trim((string) ($order['shipmentPackageStatus'] ?? $order['status'] ?? ''));
        $packageId = (int) ($order['shipmentPackageId'] ?? 0);
        if ($packageId > 0) {
            $existingAuto = automationFindOrderByPackageId($pdo, $packageId);
            if ($existingAuto && ($existingAuto['state'] ?? '') === 'verified'
                && in_array($packageStatus, ['Cancelled', 'Returned'], true)) {
                $note = 'Trendyol paket durumu: ' . $packageStatus
                    . '. GİB belgesi silinmez; iade/iptal faturası ayrı kesilir.';
                $currentErr = (string) ($existingAuto['error_message'] ?? '');
                if ($currentErr !== $note) {
                    automationUpdateOrder($pdo, (int) $existingAuto['id'], ['error_message' => $note]);
                    automationLog(
                        $pdo,
                        (int) $existingAuto['id'],
                        'verified',
                        'verified',
                        $note,
                        'warning'
                    );
                    $postInvoiceAlerts++;
                }
            }
        }
        if (!isset($allowedPackageStatuses[$packageStatus])) {
            $packageIdForLog = (string) ($order['shipmentPackageId'] ?? '?');
            $log("Atlandı (paket statüsü filtre dışı): pkg={$packageIdForLog} status=" . ($packageStatus ?: 'eksik'));
            $skipped++;
            continue;
        }
        if ($packageId <= 0) { $skipped++; continue; }
        $qErr = null;
        if (getGibTrendyolQueueByPackageId($dbConfig, $packageId, $qErr)) { $skipped++; continue; }
        if ($qErr !== null) {
            // DB hatasında "kuyrukta yok" varsayıp devam etmek çift fatura riski —
            // bu siparişi bu turda atla, sonraki turda tekrar denenir.
            $log("Atlandı (kuyruk sorgusu DB hatası): pkg={$packageId} err={$qErr}");
            $skipped++;
            continue;
        }
        if (trendyolOrderHasInvoiceMarker(is_array($order) ? $order : [])) { $skipped++; continue; }
        if (automationFindOrderByPackageId($pdo, $packageId)) { $skipped++; continue; }

        $orderNo  = (string) ($order['orderNumber'] ?? '');
        $custName = trim(($order['customerFirstName'] ?? '') . ' ' . ($order['customerLastName'] ?? ''));
        if ($custName === '') {
            $invAddr = $order['invoiceAddress'] ?? [];
            $custName = trim(($invAddr['firstName'] ?? '') . ' ' . ($invAddr['lastName'] ?? ''));
        }
        $total = automationTrendyolOrderTotal(is_array($order) ? $order : []);
        $currency = (string) ($order['currencyCode'] ?? 'TRY');
        $classification = automationClassifyOrderQueue(is_array($order) ? $order : [], [
            'total_amount' => $total,
            'currency' => $currency,
        ]);
        $state = $classification['queue'] === 'invoiceable' ? 'pending_approval' : 'needs_review';
        if ($state === 'needs_review' && str_contains((string) $classification['reason'], 'Yurt disi')) {
            $skippedForeign++;
        }

        $rawJson = json_encode($order, JSON_UNESCAPED_UNICODE);
        $id = automationInsertOrder($pdo, [
            'trendyol_order_number' => $orderNo,
            'shipment_package_id' => $packageId,
            'customer_name' => $custName,
            'customer_tckn' => automationTrendyolRecipientIdentity(is_array($order) ? $order : []),
            'total_amount' => $total,
            'currency' => $currency,
            'order_data_json' => $rawJson,
            'state' => $state,
        ]);
        if ($state === 'needs_review') {
            automationUpdateOrder($pdo, $id, ['error_message' => $classification['reason']]);
            automationLog($pdo, $id, null, 'needs_review', 'İnceleme kuyruğuna alındı: ' . $classification['reason']);
            $reviewOrderIds[] = $id;
        } else {
            automationLog($pdo, $id, null, 'pending_approval', "Trendyol'dan alındı.");
            $newOrderIds[] = $id;
        }
    }

    automationMarkOrderCheck($pdo);
    $log("Yeni kesilebilir: " . count($newOrderIds)
        . ", inceleme: " . count($reviewOrderIds)
        . ", atlanan: $skipped (yurtdışı inceleme: $skippedForeign)"
        . ($postInvoiceAlerts > 0 ? ", fatura-sonrası uyarı: {$postInvoiceAlerts}" : ''));

    $pendingStmt = $pdo->query('SELECT id, total_amount FROM automation_orders WHERE state = "pending_approval" ORDER BY id');
    $pendingRows = $pendingStmt ? $pendingStmt->fetchAll(PDO::FETCH_ASSOC) : [];
    $log("Bekleyen toplam sipariş: " . count($pendingRows));

    if (empty($pendingRows)) {
        return $out . "[poll_orders] Onay bekleyen sipariş yok, Telegram'a kart gönderilmedi.\n";
    }

    $oldBatchStmt = $pdo->query('SELECT id, telegram_message_id FROM automation_batches WHERE state = "pending_approval"');
    $oldBatches = $oldBatchStmt ? $oldBatchStmt->fetchAll(PDO::FETCH_ASSOC) : [];
    foreach ($oldBatches as $oldBatch) {
        $oldId = (int) $oldBatch['id'];
        automationTransitionBatch($pdo, $oldId, 'pending_approval', 'superseded', 'Yeni batch ile birleştirildi.');
        if (!empty($oldBatch['telegram_message_id'])) {
            $editErr = null;
            $firstChat = telegramParseChatIds((string) $auto['chat_id'])[0] ?? null;
            if ($firstChat) {
                telegramEditMessageText(
                    $auto['bot_token'],
                    $firstChat,
                    (int) $oldBatch['telegram_message_id'],
                    "♻️ <b>Batch #{$oldId} güncellendi</b>\nYeni siparişlerle birleştirildi. Aşağıdaki güncel kartı kullan.",
                    [],
                    $editErr
                );
            }
        }
    }

    $batchId = automationCreateBatch($pdo, count($pendingRows));
    $ids = array_map('intval', array_column($pendingRows, 'id'));
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $pdo->prepare("UPDATE automation_orders SET batch_id = ? WHERE id IN ($placeholders)")
        ->execute(array_merge([$batchId], $ids));
    automationLogBatch($pdo, $batchId, null, 'pending_approval',
        count($pendingRows) . " sipariş gruplandı (" . count($newOrderIds) . " yeni + " . (count($pendingRows) - count($newOrderIds)) . " bekleyen).");

    $autoLimit = (float) ($auto['auto_approve_under_amount'] ?? 0);
    $allUnderLimit = $autoLimit > 0;
    if ($allUnderLimit) {
        foreach ($pendingRows as $o) {
            // Eksik/bozuk payload'dan gelen 0 TL tutar otomatik onaylanmaz.
            if (!automationTrendyolAmountIsAutoApprovable((float) $o['total_amount'], $autoLimit)) {
                $allUnderLimit = false;
                break;
            }
        }
    }

    if ($allUnderLimit) {
        automationTransitionBatch($pdo, $batchId, 'pending_approval', 'approved', 'Otomatik onay (hepsi < ' . $autoLimit . ' TL).');
        automationProcessApprovedBatch($pdo, $dbConfig, $config, $auto, $batchId);
        return $out . "[poll_orders] Batch #{$batchId} otomatik onaylandı.\n";
    }

    $batchOrders = automationGetBatchOrders($pdo, $batchId);
    $card = telegramFormatBatchCard($batchId, $batchOrders);
    $keyboard = telegramBatchApprovalKeyboard($batchId);
    $tgErr = null;
    $tgResults = telegramBroadcastMessage($auto['bot_token'], $auto['chat_id'], $card, $keyboard, $tgErr);
    $firstMsgId = 0;
    foreach ($tgResults as $chatId => $r) {
        if (!empty($r['response']['ok'])) {
            $firstMsgId = (int) ($r['response']['result']['message_id'] ?? 0);
            break;
        }
    }
    if ($firstMsgId > 0) {
        automationUpdateBatch($pdo, $batchId, ['telegram_message_id' => $firstMsgId]);
        $log("Batch #{$batchId} broadcast edildi (" . count($tgResults) . " chat, ilk msg_id={$firstMsgId}).");
    } else {
        automationLogBatch($pdo, $batchId, 'pending_approval', 'pending_approval', 'Telegram broadcast hatası: ' . ($tgErr ?? '?'), 'warning');
        $log("Batch #{$batchId} Telegram broadcast hatası: " . ($tgErr ?? '?'));
    }

    return $out;
}

// CLI'dan direkt çağrıldıysa çalıştır.
// AUTOMATION_SKIP_CLI_RUN: test harness'ları fonksiyonları yükleyip kendi
// config'leriyle çağırabilsin diye otomatik koşuyu atlar.
if (PHP_SAPI === 'cli' && !defined('AUTOMATION_SKIP_CLI_RUN')) {
    @ini_set('session.use_cookies', '0');
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    $forceRun = in_array('--force', $argv ?? [], true);
    echo runAutomationPollOrders($forceRun, $dbConfig, $config);
    exit(0);
}
