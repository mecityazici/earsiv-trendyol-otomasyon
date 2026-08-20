<?php
/**
 * Telegram update handler cron — batch modu.
 *
 * İki şekilde çağrılır:
 *   1. CLI cron job: php cron/automation_poll_telegram.php
 *   2. Web action handler: runAutomationPollTelegram($dbConfig, $config)
 *
 * GÜVENLİK: .htaccess cron/ blokeli; ekstra olarak direct invoke guard:
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli' && !defined('AUTOMATION_INTERNAL_INVOKE')) {
    if (basename($_SERVER['SCRIPT_NAME'] ?? '') === basename(__FILE__)) {
        http_response_code(403);
        exit('Forbidden.');
    }
}

require_once __DIR__ . '/../app/bootstrap.php';
require_once __DIR__ . '/../app/automation/db.php';
require_once __DIR__ . '/../app/automation/telegram.php';
require_once __DIR__ . '/../app/automation/state_machine.php';

function runAutomationPollTelegram(array $dbConfig, array $config): string
{
    $pdoErr = null;
    $pdo = getTrendyolPdo($dbConfig, $pdoErr);
    if (!$pdo) {
        return "[poll_tg] DB hatası: $pdoErr\n";
    }

    // Tek instance garantisi: poll_orders ile aynı kilit — batch state geçişleri
    // (onay, SMS imza) sipariş polling ile aynı anda koşup yarışmasın.
    // SMS kodu zaman duyarlı (GİB kodu dakikalar içinde geçersizleşir) — sipariş
    // polling'in aksine turu hemen atlamak pahalı; kilidi 60 sn'ye kadar bekle.
    // Kilit alınamazsa update'ler Telegram kuyruğunda kalır (offset ilerlemez),
    // bir sonraki turda işlenir.
    if (!automationAcquireLock($pdo, 60)) {
        return "[poll_tg] Başka bir otomasyon işlemi çalışıyor (kilit alınamadı), bu tur atlandı.\n";
    }
    try {
        return runAutomationPollTelegramLocked($pdo, $dbConfig, $config);
    } catch (Throwable $e) {
        automationLogCrash($dbConfig, 'poll_telegram', $e);
        return '[poll_tg] KRİTİK HATA: ' . $e->getMessage() . " (detay: app/storage/automation_error.log)\n";
    } finally {
        automationReleaseLock($pdo);
    }
}

function runAutomationPollTelegramLocked(PDO $pdo, array $dbConfig, array $config): string
{
    $out = '';
    $log = function (string $msg) use (&$out): void {
        $out .= '[poll_tg] ' . $msg . "\n";
    };

    $auto = automationLoadConfig($pdo);
    if (empty($auto['enabled']) || empty($auto['bot_token']) || empty($auto['chat_id'])) {
        return "[poll_tg] Otomasyon kapalı veya bot ayarı yok.\n";
    }

    automationMarkTelegramPoll($pdo);

    // Ölü süreçten kalan sıkışmış batch'leri temizle (kilit altındayız — güvenli).
    automationRecoverStuckBatches($pdo, $auto, $log);

    $offset = ((int) $auto['last_telegram_update_id']) + 1;
    $err = null;
    $updates = telegramGetUpdates($auto['bot_token'], $offset, 0, $err);
    if (!is_array($updates)) {
        return $out . "[poll_tg] getUpdates hatası: $err\n";
    }
    $log(count($updates) . " update (offset=$offset)");

    $processed = 0;
    $maxUpdateId = (int) $auto['last_telegram_update_id'];

    foreach ($updates as $upd) {
        $updateId = (int) ($upd['update_id'] ?? 0);

        try {
            if (automationHandleTelegramUpdate($pdo, $dbConfig, $config, $auto, $upd)) {
                $processed++;
            }
        } catch (Throwable $e) {
            automationLogCrash($dbConfig, "poll_telegram update #{$updateId}", $e);
            $log("Update {$updateId} işlenirken hata: " . $e->getMessage());
        }

        // Offset'i (Telegram ACK'i) update TAM işlenip yanıtlandıktan SONRA ilerlet.
        // ÖNCEDEN işlemeden önce ilerletiliyordu; dakikalık otomatik cron ile manuel
        // tetikleme aynı offset'i paylaştığından, bir tüketici mesajı işlemeden ACK'leyip
        // diğerine boş bırakabiliyor VE geçerli bir kod bile sessizce kaybolabiliyordu.
        // Artık kazanan tüketici mesajı işleyip Telegram'a yanıt verdikten SONRA ACK'ler.
        // Exception'da bile ilerletiriz (yukarıda loglandı) — poison-message sonsuz
        // döngüsünü önler, ama update kaybolmadan önce en az bir kez tam işlenir.
        if ($updateId > $maxUpdateId) {
            $maxUpdateId = $updateId;
            automationUpdateLastUpdateId($pdo, $maxUpdateId);
        }
    }

    $log("İşlenen: $processed, son update_id: $maxUpdateId");

    return $out;
}

/**
 * Tek bir Telegram update'ini işler. true dönerse update "işlendi" sayılır.
 */
function automationHandleTelegramUpdate(PDO $pdo, array $dbConfig, array $config, array $auto, array $upd): bool
{
    if (isset($upd['callback_query'])) {
        $cb = $upd['callback_query'];
        $cbId = (string) ($cb['id'] ?? '');
        $data = (string) ($cb['data'] ?? '');
        $chatId = (string) ($cb['message']['chat']['id'] ?? '');
        $msgId = (int) ($cb['message']['message_id'] ?? 0);
        if (!telegramIsAuthorizedChat($auto['chat_id'], $chatId)) {
            telegramAnswerCallback($auto['bot_token'], $cbId, 'Yetkisiz.', true);
            return false;
        }

        if (preg_match('/^batch_(approve|reject):(\d+)$/', $data, $m)) {
            $cmd = $m[1];
            $batchId = (int) $m[2];
            $batch = automationFindBatchById($pdo, $batchId);
            if (!$batch) {
                telegramAnswerCallback($auto['bot_token'], $cbId, 'Batch bulunamadı.', true);
                return false;
            }
            if ($batch['state'] !== 'pending_approval') {
                telegramAnswerCallback($auto['bot_token'], $cbId, 'Zaten işlendi: ' . $batch['state']);
                return false;
            }

            if ($cmd === 'approve') {
                automationTransitionBatch($pdo, $batchId, 'pending_approval', 'approved', 'Telegram onayı.');
                telegramAnswerCallback($auto['bot_token'], $cbId, '✅ Onaylandı, faturalar oluşturuluyor…');
                $edErr = null;
                telegramEditMessageText($auto['bot_token'], $chatId, $msgId,
                    "✅ <b>Batch #{$batchId} onaylandı</b>\n{$batch['order_count']} sipariş için taslaklar oluşturuluyor…",
                    [], $edErr);
                automationProcessApprovedBatch($pdo, $dbConfig, $config, $auto, $batchId);
            } else {
                automationTransitionBatch($pdo, $batchId, 'pending_approval', 'rejected', 'Telegram red.');
                $pdo->prepare('UPDATE automation_orders SET state = "rejected" WHERE batch_id = :bid')
                    ->execute([':bid' => $batchId]);
                telegramAnswerCallback($auto['bot_token'], $cbId, '🚫 Atlandı.');
                $edErr = null;
                telegramEditMessageText($auto['bot_token'], $chatId, $msgId,
                    "🚫 <b>Batch #{$batchId} atlandı</b>\n{$batch['order_count']} sipariş işlenmedi.",
                    [], $edErr);
            }
            return true;
        }

        if (preg_match('/^(approve|reject|postpone|retry|cancel):(\d+)$/', $data, $m)) {
            telegramAnswerCallback($auto['bot_token'], $cbId, 'Bu kart eski format, lütfen yeni siparişleri bekle.');
            return false;
        }

        telegramAnswerCallback($auto['bot_token'], $cbId, 'Geçersiz işlem.');
        return false;
    }

    if (isset($upd['message'])) {
        $msg = $upd['message'];
        $chatId = (string) ($msg['chat']['id'] ?? '');
        $text = trim((string) ($msg['text'] ?? ''));
        if (!telegramIsAuthorizedChat($auto['chat_id'], $chatId)) {
            // Yetkisiz sohbetten SMS kodu benzeri metin veya komut geldiyse SESSİZ KALMA:
            // kullanıcı büyük ihtimalle yanlış/eklenmemiş bir sohbetten yazıyor. Chat id'yi
            // söyle ki Ayarlar'daki Chat ID listesine ekleyebilsin. (Rastgele sohbet
            // gürültüsüne yanıt vermemek için yalnız kod/komut biçimli metinlere cevap ver.)
            if ($text !== '' && (automationLooksLikeSmsCode($text) || str_starts_with($text, '/'))) {
                $uErr = null;
                telegramSendMessage($auto['bot_token'], $chatId,
                    "⚠️ Bu sohbet otomasyonda yetkili değil (chat id: <code>" . htmlspecialchars($chatId) . "</code>).\n"
                        . "Panel → Otomasyon Ayarları → Chat ID listesine bu id'yi eklersen buradan da kod girebilirsin.",
                    null, $uErr);
            }
            return false;
        }
        // GİB SMS kodu 6 karakter ALFANÜMERİK'tir (ör. "DMP2BG") — sadece rakam değil.
        if (automationLooksLikeSmsCode($text)) {
            $waiting = automationFindWaitingSmsBatch($pdo);
            if (!$waiting) {
                $sErr = null;
                telegramBroadcastMessage($auto['bot_token'], $auto['chat_id'],
                    "ℹ️ SMS kodu bekleyen bir batch yok.", null, $sErr);
                return false;
            }
            $sErr = null;
            telegramBroadcastMessage($auto['bot_token'], $auto['chat_id'],
                "📥 Kod alındı, Batch #{$waiting['id']} imzalanıyor…", null, $sErr);
            automationProcessSmsCodeBatch($pdo, $dbConfig, $config, $auto, (int) $waiting['id'], $text);
            return true;
        }
        if ($text === '/status' || $text === '/gunluk') {
            $counts = automationCountByState($pdo);
            $waitingBatches = automationCountWaitingSmsBatches($pdo);
            $period = null;
            if ($text === '/gunluk') {
                $today = (new DateTimeImmutable('now', new DateTimeZone('Europe/Istanbul')))->format('Y-m-d');
                $period = automationPeriodSummary($pdo, $today, $today);
            }
            $sErr = null;
            telegramBroadcastMessage(
                $auto['bot_token'],
                $auto['chat_id'],
                telegramFormatOperatorStatus($counts, $waitingBatches, $period),
                null,
                $sErr
            );
            return true;
        }
    }

    return false;
}

// CLI'dan direkt çağrıldıysa çalıştır.
// AUTOMATION_SKIP_CLI_RUN: test harness'ları fonksiyonları yükleyip kendi
// config'leriyle çağırabilsin diye otomatik koşuyu atlar.
if (PHP_SAPI === 'cli' && !defined('AUTOMATION_SKIP_CLI_RUN')) {
    @ini_set('session.use_cookies', '0');
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    echo runAutomationPollTelegram($dbConfig, $config);
    exit(0);
}
