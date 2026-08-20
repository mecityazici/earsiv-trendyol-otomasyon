<?php
declare(strict_types=1);

/**
 * Telegram Bot API wrapper for the automation flow.
 * Uses the bot token from automation_config. All calls are short-lived
 * and bounded by a 10s timeout so cron jobs do not block.
 */

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;

/**
 * Bot token URL yolunda taşındığı için Guzzle/PHP istisna mesajları tam istek
 * URI'sini içerebiliyor (örn. "cURL error 28: ... for https://api.telegram.org/bot<TOKEN>/getUpdates").
 * Bu metin hem admin panelinde ekrana basılıyor hem de cron log dosyasına yazılıyor;
 * bu yüzden $error'a atanmadan ÖNCE kaynağında maskelenir.
 */
function telegramRedactToken(string $message, string $botToken = ''): string
{
    if ($botToken !== '') {
        $message = str_replace($botToken, '***', $message);
    }
    return (string) preg_replace('#/bot\d{6,}:[A-Za-z0-9_\-]{20,}#', '/bot***', $message);
}

function telegramApiCall(string $botToken, string $method, array $params = [], ?string &$error = null): ?array
{
    if ($botToken === '') {
        $error = 'Bot token tanımlı değil.';
        return null;
    }
    $url = 'https://api.telegram.org/bot' . $botToken . '/' . $method;
    try {
        $client = new Client([
            'timeout' => 10.0,
            'connect_timeout' => 5.0,
            'http_errors' => false,
        ]);
        $response = $client->post($url, [
            'json' => $params,
            'headers' => ['Accept' => 'application/json'],
        ]);
        $body = (string) $response->getBody();
        $data = json_decode($body, true);
        if (!is_array($data)) {
            $error = 'Telegram yanıtı çözümlenemedi: ' . telegramRedactToken(substr($body, 0, 200), $botToken);
            return null;
        }
        if (empty($data['ok'])) {
            $error = 'Telegram API hatası: ' . ($data['description'] ?? 'bilinmeyen');
            return $data;
        }
        return $data;
    } catch (GuzzleException $e) {
        $error = 'HTTP hatası: ' . telegramRedactToken($e->getMessage(), $botToken);
        return null;
    } catch (Throwable $e) {
        $error = 'Beklenmeyen hata: ' . telegramRedactToken($e->getMessage(), $botToken);
        return null;
    }
}

function telegramSendMessage(string $botToken, string $chatId, string $text, ?array $inlineKeyboard = null, ?string &$error = null): ?array
{
    $params = [
        'chat_id' => $chatId,
        'text' => $text,
        'parse_mode' => 'HTML',
        'disable_web_page_preview' => true,
    ];
    if ($inlineKeyboard) {
        $params['reply_markup'] = ['inline_keyboard' => $inlineKeyboard];
    }
    return telegramApiCall($botToken, 'sendMessage', $params, $error);
}

function telegramEditMessageText(string $botToken, string $chatId, int $messageId, string $text, ?array $inlineKeyboard = null, ?string &$error = null): ?array
{
    $params = [
        'chat_id' => $chatId,
        'message_id' => $messageId,
        'text' => $text,
        'parse_mode' => 'HTML',
        'disable_web_page_preview' => true,
    ];
    if ($inlineKeyboard !== null) {
        $params['reply_markup'] = ['inline_keyboard' => $inlineKeyboard];
    }
    return telegramApiCall($botToken, 'editMessageText', $params, $error);
}

function telegramAnswerCallback(string $botToken, string $callbackQueryId, string $text = '', bool $alert = false, ?string &$error = null): ?array
{
    return telegramApiCall($botToken, 'answerCallbackQuery', [
        'callback_query_id' => $callbackQueryId,
        'text' => $text,
        'show_alert' => $alert,
    ], $error);
}

function telegramGetUpdates(string $botToken, int $offset = 0, int $timeout = 0, ?string &$error = null): ?array
{
    $data = telegramApiCall($botToken, 'getUpdates', [
        'offset' => $offset,
        'timeout' => $timeout,
        'allowed_updates' => ['message', 'callback_query'],
    ], $error);
    if (!$data || empty($data['ok'])) {
        return null;
    }
    return $data['result'] ?? [];
}

function telegramSendDocument(string $botToken, string $chatId, string $filePath, string $caption = '', ?string &$error = null): ?array
{
    if (!file_exists($filePath)) {
        $error = 'Dosya bulunamadı: ' . $filePath;
        return null;
    }
    $url = 'https://api.telegram.org/bot' . $botToken . '/sendDocument';
    try {
        $client = new Client([
            'timeout' => 30.0,
            'connect_timeout' => 5.0,
            'http_errors' => false,
        ]);
        $response = $client->post($url, [
            'multipart' => [
                ['name' => 'chat_id', 'contents' => $chatId],
                ['name' => 'caption', 'contents' => $caption],
                ['name' => 'parse_mode', 'contents' => 'HTML'],
                ['name' => 'document', 'contents' => fopen($filePath, 'rb'), 'filename' => basename($filePath)],
            ],
        ]);
        $body = (string) $response->getBody();
        $data = json_decode($body, true);
        if (!is_array($data) || empty($data['ok'])) {
            $error = 'Telegram document hatası: ' . ($data['description'] ?? substr($body, 0, 200));
            return null;
        }
        return $data;
    } catch (Throwable $e) {
        $error = 'Document gönderme hatası: ' . $e->getMessage();
        return null;
    }
}

/**
 * Builds the order summary card sent to the user for approval.
 * Returns plain HTML.
 */
function telegramFormatOrderCard(array $order, array $rawOrderData = []): string
{
    $orderNo = htmlspecialchars($order['trendyol_order_number'] ?? '?', ENT_QUOTES, 'UTF-8');
    $pkgId   = htmlspecialchars((string)($order['shipment_package_id'] ?? '?'), ENT_QUOTES, 'UTF-8');
    $cust    = htmlspecialchars($order['customer_name'] ?? '?', ENT_QUOTES, 'UTF-8');
    $total   = number_format((float)($order['total_amount'] ?? 0), 2, ',', '.');
    $cur     = htmlspecialchars($order['currency'] ?? 'TRY', ENT_QUOTES, 'UTF-8');

    $lines = '';
    if (!empty($rawOrderData['lines']) && is_array($rawOrderData['lines'])) {
        foreach ($rawOrderData['lines'] as $line) {
            $name = htmlspecialchars((string)($line['productName'] ?? ''), ENT_QUOTES, 'UTF-8');
            $qty  = (float) ($line['quantity'] ?? 0);
            $price = number_format((float)($line['amount'] ?? $line['price'] ?? 0), 2, ',', '.');
            $lines .= sprintf("• %s × %s = %s %s\n", $name, rtrim(rtrim(number_format($qty,2,',','.'),'0'),','), $price, $cur);
        }
    }

    $msg  = "📦 <b>Yeni Sipariş</b>\n";
    $msg .= "<b>Sipariş No:</b> {$orderNo}\n";
    $msg .= "<b>Paket No:</b> {$pkgId}\n";
    $msg .= "<b>Müşteri:</b> {$cust}\n";
    $msg .= "<b>Tutar:</b> {$total} {$cur}\n";
    if ($lines !== '') {
        $msg .= "\n<b>Ürünler:</b>\n" . $lines;
    }
    $msg .= "\n<i>Fatura kesilsin mi?</i>";
    return $msg;
}

function telegramOrderApprovalKeyboard(int $automationOrderId): array
{
    return [
        [
            ['text' => '✅ Fatura Kes',   'callback_data' => "approve:{$automationOrderId}"],
            ['text' => '❌ Atla',          'callback_data' => "reject:{$automationOrderId}"],
        ],
        [
            ['text' => '⏰ Sonra',         'callback_data' => "postpone:{$automationOrderId}"],
        ],
    ];
}

function telegramRetryKeyboard(int $automationOrderId): array
{
    return [[
        ['text' => '🔁 Yeniden Dene', 'callback_data' => "retry:{$automationOrderId}"],
        ['text' => '🚫 İptal',         'callback_data' => "cancel:{$automationOrderId}"],
    ]];
}

/**
 * Batch (toplu) sipariş kartı: N siparişi tek mesajda listele, tek butonla onay.
 *
 * Her sipariş için detay satırları:
 *   - Sipariş no, müşteri adı, tutar
 *   - Tarih, paket durumu, şehir/ilçe, VKN/TCKN
 *   - Ürünler (ilk 3, fazlası "+N daha")
 *
 * Telegram mesaj limiti 4096 karakter — eğer aşılırsa son siparişler
 * kısaltılıp "+N sipariş daha — Dashboard'da gör" notu eklenir.
 */
/**
 * Comma-separated chat ID stringini parse eder, geçerli ID'leri döndürür.
 * Örnek: "123,456" → ["123","456"]
 */
function telegramParseChatIds(string $csv): array
{
    return array_values(array_filter(array_map('trim', explode(',', $csv)), 'strlen'));
}

function telegramIsAuthorizedChat(string $csv, string $candidate): bool
{
    return in_array((string) $candidate, telegramParseChatIds($csv), true);
}

/**
 * GİB e-Arşiv SMS onay kodu formatı: 6 karakter ALFANÜMERİK (harf VE/VEYA rakam),
 * örn. "DMP2BG". Kod yalnız rakamdan ibaret DEĞİLDİR — bu yüzden \d{6} yanlıştı.
 * 6 karakter şartı "evet"/"tamam" gibi kısa kelimeleri de eler (retry mantığı zaten
 * nadir 6-harfli kelime yanlış-pozitiflerine karşı batch'i korur).
 */
function automationLooksLikeSmsCode(string $text): bool
{
    return (bool) preg_match('/^[A-Za-z0-9]{6}$/', trim($text));
}

/**
 * Mesajı tüm authorized chat'lere gönderir. Her chat için ayrı response döner.
 * İlk başarılı gönderim yeter — diğerleri fail olsa da devam eder.
 */
function telegramBroadcastMessage(string $botToken, string $chatIdsCsv, string $text, ?array $inlineKeyboard = null, ?string &$error = null): array
{
    $ids = telegramParseChatIds($chatIdsCsv);
    $results = [];
    $errors = [];
    foreach ($ids as $chatId) {
        $err = null;
        $resp = telegramSendMessage($botToken, $chatId, $text, $inlineKeyboard, $err);
        $results[$chatId] = ['response' => $resp, 'error' => $err];
        if ($err !== null && $err !== '') {
            $errors[] = "$chatId: $err";
        }
    }
    if (count($errors) === count($ids)) {
        $error = 'Tüm gönderimler başarısız: ' . implode('; ', $errors);
    }
    return $results;
}

function telegramBroadcastDocument(string $botToken, string $chatIdsCsv, string $filePath, string $caption = '', ?string &$error = null): array
{
    $ids = telegramParseChatIds($chatIdsCsv);
    $results = [];
    foreach ($ids as $chatId) {
        $err = null;
        $resp = telegramSendDocument($botToken, $chatId, $filePath, $caption, $err);
        $results[$chatId] = ['response' => $resp, 'error' => $err];
    }
    return $results;
}

function telegramFormatBatchCard(int $batchId, array $orders): string
{
    $count = count($orders);
    $total = 0.0;
    $currency = 'TRY';

    // İlk hesap: detaylı format
    $detailed = [];
    foreach ($orders as $i => $o) {
        $num = $i + 1;
        $orderNo = htmlspecialchars((string)($o['trendyol_order_number'] ?? '?'), ENT_QUOTES, 'UTF-8');
        $cust    = htmlspecialchars((string)($o['customer_name'] ?? '?'), ENT_QUOTES, 'UTF-8');
        $amt     = (float) ($o['total_amount'] ?? 0);
        $total  += $amt;
        $amtStr  = number_format($amt, 2, ',', '.');
        if (!empty($o['currency'])) $currency = (string) $o['currency'];

        $raw = is_string($o['order_data_json'] ?? null)
            ? json_decode((string) $o['order_data_json'], true)
            : null;

        $orderDateStr = '';
        $statusStr = '';
        $locStr = '';
        $idStr = '';
        $productsStr = '';

        if (is_array($raw)) {
            $tsMs = (int) ($raw['orderDate'] ?? 0);
            if ($tsMs > 0) {
                try {
                    $orderDateStr = (new DateTimeImmutable('@' . intval($tsMs / 1000)))
                        ->setTimezone(new DateTimeZone('Europe/Istanbul'))
                        ->format('d.m.Y');
                } catch (Exception) {}
            }
            $statusStr = (string) ($raw['shipmentPackageStatus'] ?? $raw['status'] ?? '');
            $invAddr = $raw['invoiceAddress'] ?? [];
            $shipAddr = $raw['shipmentAddress'] ?? [];
            $city = (string) ($shipAddr['city'] ?? $invAddr['city'] ?? '');
            $district = (string) ($shipAddr['district'] ?? $invAddr['district'] ?? '');
            $locStr = trim($city . ($district !== '' && $district !== $city ? ' / ' . $district : ''));

            $idStr = (string) ($invAddr['taxNumber'] ?? $raw['taxNumber'] ?? $raw['identityNumber'] ?? $raw['tcIdentityNumber'] ?? '');

            $linesArr = is_array($raw['lines'] ?? null) ? $raw['lines'] : [];
            $prodNames = [];
            foreach (array_slice($linesArr, 0, 3) as $ln) {
                $name = trim((string) ($ln['productName'] ?? ''));
                $qty = (float) ($ln['quantity'] ?? 1);
                if ($name !== '') {
                    $name = mb_strimwidth($name, 0, 28, '…', 'UTF-8');
                    $qtyStr = rtrim(rtrim(number_format($qty, 2, ',', '.'), '0'), ',');
                    $prodNames[] = "{$name} ×{$qtyStr}";
                }
            }
            if (count($linesArr) > 3) {
                $prodNames[] = '+' . (count($linesArr) - 3) . ' daha';
            }
            $productsStr = implode(', ', $prodNames);
        }

        $block  = "<b>{$num}.</b> <code>{$orderNo}</code>  <b>{$cust}</b>  —  <b>{$amtStr} {$currency}</b>\n";
        $meta = [];
        if ($orderDateStr !== '') $meta[] = "📅 " . htmlspecialchars($orderDateStr);
        if ($statusStr !== '')    $meta[] = "📦 " . htmlspecialchars($statusStr);
        if ($locStr !== '')       $meta[] = "📍 " . htmlspecialchars($locStr);
        if ($idStr !== '')        $meta[] = "🆔 <code>" . htmlspecialchars($idStr) . "</code>";
        if ($meta) $block .= "   " . implode("  ", $meta) . "\n";
        if ($productsStr !== '') $block .= "   🛒 " . htmlspecialchars($productsStr) . "\n";
        $detailed[] = $block;
    }

    $totalStr = number_format($total, 2, ',', '.');

    $header  = "📦 <b>{$count} yeni sipariş</b>  (Batch #{$batchId})\n";
    $header .= "💰 <b>Toplam:</b> {$totalStr} {$currency}\n";
    $footer  = "\n<i>Hepsi için tek SMS ile fatura kesilsin mi?</i>";

    // Mesaj limit kontrolü: Telegram HTML 4096 char. Aşılırsa son N siparişi kısalt.
    $body = implode("\n", $detailed);
    $full = $header . "\n" . $body . $footer;

    if (mb_strlen($full) <= 3800) {
        return $full;
    }

    // Limit aşıldı: bazılarını kompakt göster
    $compactBody = '';
    $shown = 0;
    foreach ($detailed as $i => $block) {
        if (mb_strlen($header . "\n" . $compactBody . $block . $footer) > 3600) {
            $remaining = $count - $shown;
            $compactBody .= "\n<i>… ve {$remaining} sipariş daha — detay için Dashboard'a bak.</i>";
            break;
        }
        $compactBody .= $block . "\n";
        $shown++;
    }
    return $header . "\n" . $compactBody . $footer;
}

function telegramBatchApprovalKeyboard(int $batchId): array
{
    return [
        [
            ['text' => '✅ Hepsini Kes', 'callback_data' => "batch_approve:{$batchId}"],
            ['text' => '❌ Hepsini Atla', 'callback_data' => "batch_reject:{$batchId}"],
        ],
    ];
}

function telegramFormatOperatorStatus(array $orderCounts, int $waitingSmsBatches = 0, ?array $period = null): string
{
    $lines = ['📊 <b>Durum</b>'];
    foreach ([
        'pending_approval' => '⏳ Onay bekliyor',
        'needs_review' => '🔎 İnceleme',
        'invoice_created' => '📝 Taslak',
        'creation_unknown' => '⚠️ Sonucu belirsiz',
        'waiting_sms_code' => '📲 SMS sipariş',
        'verified' => '✅ Tamamlandı',
        'failed' => '❌ Başarısız',
        'rejected' => '🚫 Atlandı',
    ] as $st => $lbl) {
        $lines[] = "{$lbl}: <b>" . ((int) ($orderCounts[$st] ?? 0)) . '</b>';
    }
    $lines[] = '📲 SMS bekleyen batch: <b>' . $waitingSmsBatches . '</b>';
    if (is_array($period)) {
        $lines[] = '';
        $lines[] = '📅 <b>Dönem</b> ' . htmlspecialchars((string) ($period['from'] ?? ''))
            . ' – ' . htmlspecialchars((string) ($period['to'] ?? ''));
        $lines[] = 'İmzalanan: <b>' . ((int) ($period['signed_count'] ?? 0)) . '</b> / '
            . number_format((float) ($period['signed_amount'] ?? 0), 2, ',', '.') . ' TL';
        $lines[] = 'Trendyol’a giden: <b>' . ((int) ($period['uploaded_count'] ?? 0)) . '</b>';
        $lines[] = 'Belirsiz açık: <b>' . ((int) ($period['unknown_open'] ?? 0)) . '</b>';
        $lines[] = 'İnceleme açık: <b>' . ((int) ($period['needs_review_open'] ?? 0)) . '</b>';
    }
    return implode("\n", $lines);
}
