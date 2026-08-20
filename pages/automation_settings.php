<?php
require_once __DIR__ . '/../app/automation/db.php';
require_once __DIR__ . '/../app/automation/telegram.php';

$pdoErr = null;
$pdo = getTrendyolPdo($dbConfig, $pdoErr);
$autoCfg = $pdo ? automationLoadConfig($pdo) : [
    'enabled' => false,
    'bot_token' => '',
    'chat_id' => '',
    'polling_hours' => '9,14,18',
    'auto_approve_under_amount' => 0,
    'lookback_days' => 14,
    'last_telegram_update_id' => 0,
    'last_order_check_at' => null,
];

// Detect chat IDs from pending /start messages without consuming them. The settings
// page peeks from the cron's persisted offset but never advances that offset itself.
$detectedChats = [];
$detectError = null;
if (!empty($autoCfg['bot_token'])) {
    // Peek only after the last update processed by cron. A negative offset drops
    // older pending updates from Telegram's queue; this positive offset does not
    // acknowledge the /start messages returned by this request.
    $lastProcessedUpdateId = max(0, (int) ($autoCfg['last_telegram_update_id'] ?? 0));
    $peekOffset = $lastProcessedUpdateId < PHP_INT_MAX ? $lastProcessedUpdateId + 1 : PHP_INT_MAX;
    $updates = telegramGetUpdates($autoCfg['bot_token'], $peekOffset, 0, $detectError);
    if (is_array($updates)) {
        $existing = telegramParseChatIds((string) ($autoCfg['chat_id'] ?? ''));
        foreach ($updates as $upd) {
            $cid = $upd['message']['chat']['id'] ?? ($upd['callback_query']['message']['chat']['id'] ?? null);
            $name = $upd['message']['from']['first_name'] ?? ($upd['callback_query']['from']['first_name'] ?? '');
            if ($cid) {
                $cidStr = (string) $cid;
                if (!isset($detectedChats[$cidStr])) {
                    $detectedChats[$cidStr] = [
                        'id' => $cidStr,
                        'name' => $name,
                        'already_added' => in_array($cidStr, $existing, true),
                    ];
                }
            }
        }
    }
}
?>

<h2 style="margin-bottom: 20px; color: #333;">🤖 Otomasyon Ayarları (Telegram Bot)</h2>
<p style="margin-bottom: 15px; color: #555;">
    Yeni Trendyol siparişleri geldiğinde Telegram bot üzerinden fatura kesme akışı tetiklenir.
    Bot, "Fatura kesilsin mi?" butonu yollar; onayladığında SMS başlatılır, SMS kodunu Telegram'a yazınca
    fatura imzalanır, indirilir ve Trendyol'a yüklenir.
</p>

<?php if ($pdoErr): ?>
<div style="background:#fee;border:1px solid #f99;padding:10px;margin-bottom:15px;color:#900;">
    DB hatası: <?= htmlspecialchars($pdoErr) ?>
</div>
<?php endif; ?>

<form method="POST" action="">
        <?= csrfField() ?>
    <input type="hidden" name="action" value="automation_save_config">
    <input type="hidden" name="page" value="automation_settings">

    <div class="form-row">
        <div class="form-group">
            <label>Otomasyon Durumu</label>
            <select name="auto_enabled">
                <option value="1" <?= !empty($autoCfg['enabled']) ? 'selected' : '' ?>>AÇIK — yeni siparişler için Telegram'a bildirim gönderilir</option>
                <option value="0" <?= empty($autoCfg['enabled']) ? 'selected' : '' ?>>KAPALI — otomasyon devre dışı</option>
            </select>
        </div>
    </div>

    <div class="form-row">
        <div class="form-group">
            <label>Telegram Bot Token *</label>
            <input type="password" name="auto_bot_token" value="" autocomplete="new-password"
                   placeholder="<?= !empty($autoCfg['bot_token']) ? '•••••••• (kayıtlı)' : '123456789:AA-NOT-A-REAL-TOKEN' ?>">
            <small style="color:#666;display:block;margin-top:4px;">@BotFather'dan /newbot ile alınır — kayıtlı token'ı korumak için boş bırak.</small>
        </div>
        <div class="form-group">
            <label>Chat ID(ler) *  <small style="font-weight:normal;color:#666;">— virgülle ayır birden fazla için</small></label>
            <input type="text" name="auto_chat_id" value="<?= htmlspecialchars($autoCfg['chat_id'] ?? '') ?>"
                   placeholder="123456789  veya  123456789,987654321">
            <small style="color:#666;display:block;margin-top:4px;">
                Tek kişi: <code>123456789</code> &nbsp;|&nbsp; Çift kişi: <code>123456789,987654321</code>
                — Listedeki tüm chat'lere bildirim gider, herhangi biri buton/SMS ile cevap verebilir.
            </small>
            <div style="margin-top:8px;padding:8px;background:#fffbeb;border:1px solid #fde68a;border-radius:4px;font-size:12px;color:#92400e;">
                ⚠️ <b>Bot bir GRUPTA ise:</b> Telegram'ın varsayılan "Group Privacy" ayarı açıkken bot,
                grupta yazılan düz metinleri (SMS kodu dahil) <b>hiç göremez</b> — yalnız butonları ve /komutları alır.
                Çözüm: BotFather → <code>/mybots</code> → Bot Settings → <b>Group Privacy → Turn off</b>,
                sonra botu gruptan çıkarıp yeniden ekle (veya botu grupta <b>yönetici</b> yap).
                Alternatif: kodu botun "SMS gönderildi" mesajına <b>yanıt (reply)</b> olarak yaz — yanıtlar privacy açıkken de ulaşır.
            </div>
            <?php if (!empty($detectedChats)): ?>
            <div style="margin-top:8px;padding:8px;background:#f8fff8;border:1px solid #cdc;border-radius:4px;font-size:13px;">
                <b>🟢 Bot'a /start atan chat'ler:</b>
                <ul style="margin:6px 0 0 18px;padding:0;">
                    <?php foreach ($detectedChats as $c): ?>
                    <li>
                        <code><?= htmlspecialchars($c['id']) ?></code>
                        <?php if ($c['name'] !== ''): ?> — <?= htmlspecialchars($c['name']) ?><?php endif; ?>
                        <?= $c['already_added'] ? ' <span style="color:#080;">✓ ekli</span>' : '' ?>
                        <?php if (!$c['already_added']): ?>
                            <form method="POST" action="" style="display:inline;margin-left:8px;">
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="automation_add_chat_id">
                                <input type="hidden" name="page" value="automation_settings">
                                <input type="hidden" name="add_chat_id" value="<?= htmlspecialchars($c['id']) ?>">
                                <button type="submit" class="btn" style="font-size:11px;padding:2px 8px;">Ekle ve kaydet</button>
                            </form>
                        <?php endif; ?>
                    </li>
                    <?php endforeach; ?>
                </ul>
                <small style="color:#555;">Yukarı kutuya virgülle ekle. Örn: <code><?= htmlspecialchars(implode(',', array_keys($detectedChats))) ?></code></small>
            </div>
            <?php elseif (!empty($autoCfg['bot_token']) && empty($autoCfg['chat_id'])): ?>
            <small style="color:#a60;display:block;margin-top:4px;">
                Bot'a Telegram'dan /start yaz, sonra bu sayfayı yenile.
                <?php if ($detectError): ?><br><span style="color:#900;">Hata: <?= htmlspecialchars($detectError) ?></span><?php endif; ?>
            </small>
            <?php endif; ?>
        </div>
    </div>

    <div class="form-row">
        <div class="form-group">
            <label>Çalışma Saatleri</label>
            <input type="text" name="auto_polling_hours" value="<?= htmlspecialchars($autoCfg['polling_hours'] ?? '9,14,18') ?>"
                   placeholder="9,14,18">
            <small style="color:#666;display:block;margin-top:4px;">Virgülle ayrılmış saatler (0-23). Cron her saat başı çalışır, bu listede ise işlem yapar.</small>
        </div>
        <div class="form-group">
            <label>Otomatik Onay Limiti (₺)</label>
            <input type="number" step="0.01" min="0" name="auto_approve_under_amount" value="<?= htmlspecialchars((string) ($autoCfg['auto_approve_under_amount'] ?? 0)) ?>">
            <small style="color:#666;display:block;margin-top:4px;">0 = devre dışı. Bu tutarın altındaki siparişler Telegram'a sormadan kesilir.</small>
        </div>
    </div>

    <div class="form-row">
        <div class="form-group">
            <label>Hangi durumdaki siparişlere fatura kesilsin?</label>
            <?php
                $selectedStatuses = array_filter(array_map('trim', explode(',', $autoCfg['order_statuses'] ?? 'Delivered')));
                $availableStatuses = [
                    'Delivered'   => '✅ Delivered (Teslim edildi) — EN GÜVENLİ, varsayılan',
                    'Shipped'     => '🚚 Shipped (Kargoda) — yasal süreye uygun',
                    'Picking'     => '📦 Picking (Toplanıyor) — riskli, iptal olabilir',
                    'Created'     => '🆕 Created (Yeni) — çok riskli, iptal olabilir',
                ];
            ?>
            <div style="border:1px solid #ccc;border-radius:4px;padding:10px;background:#fafafa;">
                <?php foreach ($availableStatuses as $st => $lbl): ?>
                <label style="display:block;margin:4px 0;font-weight:normal;">
                    <input type="checkbox" name="auto_order_statuses[]" value="<?= htmlspecialchars($st) ?>"
                           <?= in_array($st, $selectedStatuses, true) ? 'checked' : '' ?>>
                    <?= htmlspecialchars($lbl) ?>
                </label>
                <?php endforeach; ?>
            </div>
            <small style="color:#a00;display:block;margin-top:4px;font-weight:600;">
                ⚠️ Sadece <b>Delivered</b> seçmek en güvenli yöntem. İptal edilen siparişler için fatura kesilmez.
            </small>
        </div>
        <div class="form-group">
            <label>Geriye Dönük Tarama (Gün)</label>
            <input type="number" min="1" max="14" name="auto_lookback_days"
                   value="<?= htmlspecialchars((string) max(1, min(14, (int) ($autoCfg['lookback_days'] ?? 14)))) ?>">
            <small style="color:#666;display:block;margin-top:4px;">
                Cron çalışırken son kaç günün siparişlerini çeksin? Trendyol API sınırı en fazla 14 gündür (önerilen: 14 gün).
            </small>
        </div>
    </div>

    <button class="btn btn-primary" type="submit">Ayarları Kaydet</button>
    <button class="btn" type="submit" name="action" value="automation_test_telegram" style="margin-left:8px;">📨 Test Mesajı Gönder</button>
</form>

<hr style="margin:30px 0;">

<h3 style="color:#333;">Durum</h3>
<table style="width:100%;border-collapse:collapse;">
    <tr style="border-bottom:1px solid #ddd;">
        <td style="padding:6px;"><b>Son sipariş kontrol</b></td>
        <td style="padding:6px;"><?= $autoCfg['last_order_check_at'] ? htmlspecialchars($autoCfg['last_order_check_at']) : '—' ?></td>
    </tr>
    <tr style="border-bottom:1px solid #ddd;">
        <td style="padding:6px;"><b>Son Telegram update ID</b></td>
        <td style="padding:6px;"><?= (int) ($autoCfg['last_telegram_update_id'] ?? 0) ?></td>
    </tr>
</table>

<?php if ($pdo): ?>
    <?php $counts = automationCountByState($pdo); ?>
    <h3 style="color:#333;margin-top:20px;">Sipariş Sayıları</h3>
    <table style="width:100%;border-collapse:collapse;">
        <?php foreach (['pending_approval' => 'Onay bekliyor', 'waiting_sms_code' => 'SMS bekliyor',
                        'creation_unknown' => 'Taslak sonucu belirsiz',
                        'needs_review' => 'İnceleme (kesilmez)',
                        'verified' => 'Tamamlandı', 'failed' => 'Başarısız', 'rejected' => 'Atlandı'] as $st => $label): ?>
        <tr style="border-bottom:1px solid #ddd;">
            <td style="padding:6px;"><?= $label ?></td>
            <td style="padding:6px;"><?= (int) ($counts[$st] ?? 0) ?></td>
        </tr>
        <?php endforeach; ?>
    </table>
<?php endif; ?>

<hr style="margin:30px 0;">

<h3 style="color:#333;">Kurulum Adımları</h3>
<ol style="line-height:1.8;">
    <li>Telegram'da <b>@BotFather</b>'a <code>/newbot</code> yaz → bot adı + username ver → token al.</li>
    <li>Token'ı yukarıdaki forma yapıştır ve <b>Kaydet</b>.</li>
    <li>Botu Telegram'da bul, <code>/start</code> yaz.</li>
    <li>Bu sayfayı yenile — Chat ID otomatik tespit edilir, yapıştır ve kaydet.</li>
    <li><b>Test Mesajı Gönder</b> butonuyla bağlantıyı doğrula.</li>
    <li>Otomasyon Durumu = AÇIK yap.</li>
    <li>Sunucuda cron job'larını kur (Dashboard'da talimatlar var).</li>
</ol>
