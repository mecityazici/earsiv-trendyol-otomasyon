<?php
require_once __DIR__ . '/../app/automation/db.php';

$pdoErr = null;
$pdo = getTrendyolPdo($dbConfig, $pdoErr);

$stateFilter = trim((string) ($_GET['state'] ?? ''));
$searchQuery = trim((string) ($_GET['q'] ?? ''));
$attentionFilter = trim((string) ($_GET['attention'] ?? ''));
$listLimit = ($searchQuery !== '' || $attentionFilter !== '') ? 500 : 100;
$orders = $pdo ? automationListRecentOrders(
    $pdo,
    $listLimit,
    $stateFilter !== '' ? $stateFilter : null,
    $searchQuery,
    $attentionFilter !== '' ? $attentionFilter : null
) : [];
$counts = $pdo ? automationCountByState($pdo) : [];
$waitingSmsBatches = $pdo ? automationCountWaitingSmsBatches($pdo) : 0;
$postInvoiceAlerts = $pdo ? automationCountPostInvoiceAlerts($pdo) : 0;
$autoCfgDash = $pdo ? automationLoadConfig($pdo) : [];
$periodFrom = trim((string) ($_GET['period_from'] ?? ''));
$periodTo = trim((string) ($_GET['period_to'] ?? ''));
$tzDash = new DateTimeZone('Europe/Istanbul');
if ($periodFrom === '' || $periodTo === '') {
    $periodTo = (new DateTimeImmutable('now', $tzDash))->format('Y-m-d');
    $periodFrom = (new DateTimeImmutable('now', $tzDash))->modify('-29 days')->format('Y-m-d');
}
$periodSummary = $pdo ? automationPeriodSummary($pdo, $periodFrom, $periodTo) : null;

$stateLabels = [
    'pending_approval'  => '⏳ Onay bekliyor',
    'needs_review'      => '🔎 İnceleme (otomatik kesilmez)',
    'approved'          => '👍 Onaylandı',
    'creating_invoice'  => '🔨 Taslak oluşturuluyor',
    'creation_unknown'  => '⚠️ Taslak sonucu belirsiz — GİB kontrolü gerekli',
    'invoice_created'   => '📝 Taslak hazır',
    'waiting_sms_code'  => '📲 SMS kodu bekleniyor',
    'sms_completed'     => '✍️ İmzalandı',
    'downloading'       => '⬇️ İndiriliyor',
    'downloaded'        => '💾 İndirildi',
    'uploading_trendyol'=> '⬆️ Trendyola yükleniyor',
    'uploaded_trendyol' => '☑️ Yüklendi',
    'verified'          => '✅ Tamamlandı',
    'failed'            => '❌ Başarısız',
    'rejected'          => '🚫 Atlandı / çıkarıldı',
];
$selectedDetailId = (int) ($_GET['detail'] ?? 0);
$detailLogs = ($pdo && $selectedDetailId > 0) ? automationListLogs($pdo, $selectedDetailId, 100) : [];

$batches = $pdo ? automationListRecentBatches($pdo, 30) : [];

// Batch başına imzalanmayı bekleyen taslak sayısı — "Yeni SMS iste" butonu
// yalnızca gerçekten imzalanabilir taslağı olan batch'lerde gösterilir.
$signableByBatch = [];
$unknownByBatch = [];
if ($pdo && $batches) {
    $bIds = array_map(static fn ($b) => (int) $b['id'], $batches);
    $ph = implode(',', array_fill(0, count($bIds), '?'));
    $sigStmt = $pdo->prepare("SELECT batch_id, COUNT(*) AS c FROM automation_orders
        WHERE batch_id IN ($ph) AND state = 'invoice_created' AND invoice_uuid IS NOT NULL
        GROUP BY batch_id");
    $sigStmt->execute($bIds);
    foreach ($sigStmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
        $signableByBatch[(int) $r['batch_id']] = (int) $r['c'];
    }
    $unknownStmt = $pdo->prepare("SELECT batch_id, COUNT(*) AS c FROM automation_orders
        WHERE batch_id IN ($ph) AND state = 'creation_unknown'
        GROUP BY batch_id");
    $unknownStmt->execute($bIds);
    foreach ($unknownStmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
        $unknownByBatch[(int) $r['batch_id']] = (int) $r['c'];
    }
}
$batchStateLabels = [
    'pending_approval'  => '⏳ Onay bekliyor',
    'approved'          => '👍 Onaylandı',
    'creating_invoices' => '🔨 Taslaklar',
    'invoices_created'  => '📝 Taslaklar hazır',
    'waiting_sms_code'  => '📲 SMS bekliyor',
    'sms_completed'     => '✍️ İmzalandı',
    'delivering'        => '⬆️ Yükleniyor',
    'verified'          => '✅ Tamamlandı',
    'failed'            => '❌ Başarısız',
    'rejected'          => '🚫 Atlandı',
    'superseded'        => '♻️ Birleştirildi',
];
?>

<h2 style="margin-bottom: 12px; color: #333;">📊 Otomasyon Dashboard</h2>
<p style="margin:0 0 16px;color:#555;font-size:13px;">
    Son sipariş tarama: <strong><?= htmlspecialchars((string) ($autoCfgDash['last_order_check_at'] ?? '—')) ?></strong>
    · Telegram cron: <strong><?= htmlspecialchars((string) ($autoCfgDash['last_telegram_poll_at'] ?? '—')) ?></strong>
    · SMS bekleyen batch: <strong><?= (int) $waitingSmsBatches ?></strong>
</p>

<?php
    $attentionItems = [
        ['key' => 'creation_unknown', 'label' => 'Belirsiz taslak', 'count' => (int) ($counts['creation_unknown'] ?? 0), 'href' => '?page=automation_dashboard&state=creation_unknown'],
        ['key' => 'failed', 'label' => 'Başarısız', 'count' => (int) ($counts['failed'] ?? 0), 'href' => '?page=automation_dashboard&state=failed'],
        ['key' => 'waiting_sms_code', 'label' => 'SMS bekliyor', 'count' => max((int) ($counts['waiting_sms_code'] ?? 0), $waitingSmsBatches), 'href' => '?page=automation_dashboard&state=waiting_sms_code'],
        ['key' => 'needs_review', 'label' => 'İnceleme (kesilmez)', 'count' => (int) ($counts['needs_review'] ?? 0), 'href' => '?page=automation_dashboard&state=needs_review'],
        ['key' => 'post_invoice', 'label' => 'İptal/iade uyarısı', 'count' => $postInvoiceAlerts, 'href' => '?page=automation_dashboard&attention=post_invoice'],
    ];
    $attentionTotal = array_sum(array_column($attentionItems, 'count'));
?>
<div style="margin-bottom:18px;padding:14px;border-radius:8px;border:1px solid <?= $attentionTotal > 0 ? '#f0c36d' : '#c3e6cb' ?>;background:<?= $attentionTotal > 0 ? '#fff8e6' : '#f5fff5' ?>;">
    <h3 style="margin:0 0 8px;font-size:15px;">Dikkat <?= $attentionTotal > 0 ? '(' . (int) $attentionTotal . ')' : '— açık iş yok' ?></h3>
    <div style="display:flex;gap:8px;flex-wrap:wrap;">
        <?php foreach ($attentionItems as $item): ?>
            <a href="<?= htmlspecialchars($item['href']) ?>" class="btn" style="text-decoration:none;<?= $item['count'] > 0 ? 'background:#fff7ed;border:1px solid #fed7aa;color:#9a3412;' : '' ?>">
                <?= htmlspecialchars($item['label']) ?> (<?= (int) $item['count'] ?>)
            </a>
        <?php endforeach; ?>
        <?php if ((int) ($counts['needs_review'] ?? 0) > 0): ?>
            <a href="?page=automation_dashboard&amp;action=export_needs_review" class="btn" style="text-decoration:none;">Kesilmeyenler CSV</a>
        <?php endif; ?>
    </div>
</div>

<?php if ($periodSummary): ?>
<div style="margin-bottom:18px;padding:14px;border:1px solid #dbe4f0;border-radius:8px;background:#f8fbff;">
    <form method="GET" action="" style="display:flex;gap:10px;flex-wrap:wrap;align-items:end;margin-bottom:8px;">
        <input type="hidden" name="page" value="automation_dashboard">
        <label style="font-size:12px;">Dönem başlangıç
            <input type="date" name="period_from" value="<?= htmlspecialchars($periodFrom) ?>">
        </label>
        <label style="font-size:12px;">Bitiş
            <input type="date" name="period_to" value="<?= htmlspecialchars($periodTo) ?>">
        </label>
        <button class="btn btn-secondary" type="submit">Özeti göster</button>
    </form>
    <div style="display:flex;gap:18px;flex-wrap:wrap;font-size:13px;">
        <span>İmzalanan: <strong><?= (int) $periodSummary['signed_count'] ?></strong>
            (<?= number_format((float) $periodSummary['signed_amount'], 2, ',', '.') ?> TL)</span>
        <span>Trendyol’a giden: <strong><?= (int) $periodSummary['uploaded_count'] ?></strong></span>
        <span>Belirsiz açık: <strong><?= (int) $periodSummary['unknown_open'] ?></strong></span>
        <span>İnceleme açık: <strong><?= (int) $periodSummary['needs_review_open'] ?></strong></span>
        <span>Başarısız açık: <strong><?= (int) $periodSummary['failed_open'] ?></strong></span>
    </div>
</div>
<?php endif; ?>

<?php if ($pdoErr): ?>
<div style="background:#fee;border:1px solid #f99;padding:10px;margin-bottom:15px;color:#900;">
    DB hatası: <?= htmlspecialchars($pdoErr) ?>
</div>
<?php endif; ?>

<div style="display:flex;gap:12px;flex-wrap:wrap;margin-bottom:25px;padding:15px;background:#eef5ff;border:1px solid #b8d4f0;border-radius:8px;">
    <div style="flex:1;min-width:280px;">
        <h4 style="margin:0 0 6px 0;color:#06c;">🔄 Manuel Tetik — Trendyol'u Hemen Kontrol Et</h4>
        <p style="margin:0 0 8px 0;font-size:12px;color:#555;">
            Cron'u beklemeden (9/14/18) Trendyol'dan yeni siparişleri çeker, batch oluşturur, Telegram'a kart yollar.
        </p>
        <form method="POST" action="" style="margin:0;"
              onsubmit="this.querySelector('button').disabled=true; this.querySelector('button').innerText='⏳ Çalışıyor...';">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="automation_trigger_orders">
            <input type="hidden" name="page" value="automation_dashboard">
            <button type="submit" class="btn btn-primary" style="padding:10px 20px;font-size:14px;">
                🔄 Siparişleri Şimdi Çek
            </button>
        </form>
    </div>
    <div style="flex:1;min-width:280px;">
        <h4 style="margin:0 0 6px 0;color:#06c;">📥 Manuel Tetik — Telegram'ı Hemen İşle</h4>
        <p style="margin:0 0 8px 0;font-size:12px;color:#555;">
            Bekletmeden Telegram'daki buton tıklamaları + SMS kodlarını okur ve state machine'i ilerletir.
        </p>
        <form method="POST" action="" style="margin:0;"
              onsubmit="this.querySelector('button').disabled=true; this.querySelector('button').innerText='⏳ Çalışıyor...';">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="automation_trigger_telegram">
            <input type="hidden" name="page" value="automation_dashboard">
            <button type="submit" class="btn btn-primary" style="padding:10px 20px;font-size:14px;">
                📥 Telegram'ı Şimdi İşle
            </button>
        </form>
    </div>
</div>

<h3 style="margin-top:20px;color:#333;">🧺 Son Batch'ler (Toplu İşlemler)</h3>
<?php if (empty($batches)): ?>
<p style="color:#666;">Henüz batch yok. Cron çalışınca yeni siparişler batch halinde gruplanır.</p>
<?php else: ?>
<table style="width:100%;border-collapse:collapse;font-size:13px;margin-bottom:25px;">
    <thead>
        <tr style="background:#f5f5f5;border-bottom:2px solid #ddd;">
            <th style="padding:8px;text-align:left;">Batch</th>
            <th style="padding:8px;text-align:right;">Sipariş</th>
            <th style="padding:8px;text-align:right;">Başarılı</th>
            <th style="padding:8px;text-align:right;">Hatalı</th>
            <th style="padding:8px;text-align:left;">Durum</th>
            <th style="padding:8px;text-align:left;">Oluşturulma</th>
            <th style="padding:8px;text-align:left;">UUID/Hata</th>
        </tr>
    </thead>
    <tbody>
    <?php foreach ($batches as $b): ?>
        <?php
            $batchUnknown = $unknownByBatch[(int) $b['id']] ?? 0;
            $batchHasFailures = (int) $b['failed_count'] > 0;
            $rowBg = $b['state'] === 'failed'
                ? '#fff5f5'
                : (($batchUnknown > 0 || ($b['state'] === 'verified' && $batchHasFailures))
                    ? '#fff8e6'
                    : ($b['state'] === 'verified' ? '#f5fff5' : '#ffffff'));
        ?>
        <tr style="border-bottom:1px solid #eee;background:<?= $rowBg ?>;">
            <td style="padding:8px;font-weight:600;">#<?= (int) $b['id'] ?></td>
            <td style="padding:8px;text-align:right;"><?= (int) $b['order_count'] ?></td>
            <td style="padding:8px;text-align:right;color:#0a0;"><?= (int) $b['success_count'] ?></td>
            <td style="padding:8px;text-align:right;color:#a00;"><?= (int) $b['failed_count'] ?></td>
            <td style="padding:8px;">
                <?= htmlspecialchars($batchStateLabels[$b['state']] ?? $b['state']) ?>
                <?php if ($batchUnknown > 0): ?>
                    <br><small style="color:#9a6700;font-weight:600;">⚠️ <?= (int) $batchUnknown ?> belirsiz taslak — manuel GİB kontrolü</small>
                <?php endif; ?>
            </td>
            <td style="padding:8px;font-size:11px;color:#666;"><?= htmlspecialchars($b['created_at']) ?></td>
            <td style="padding:8px;font-size:11px;color:#555;">
                <?php if (!empty($b['sms_operation_id'])): ?>
                    OID: <code><?= htmlspecialchars(substr($b['sms_operation_id'], 0, 12)) ?>…</code><br>
                <?php endif; ?>
                <?php if (!empty($b['error_message'])): ?>
                    <span style="color:#a00;"><?= htmlspecialchars(mb_strimwidth($b['error_message'], 0, 80, '…')) ?></span>
                <?php endif; ?>
                <?php $signable = $signableByBatch[(int) $b['id']] ?? 0; ?>
                <?php if ($b['state'] === 'waiting_sms_code'): ?>
                    <form method="POST" action="" style="margin-top:6px;display:flex;gap:6px;align-items:center;flex-wrap:wrap;">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="automation_submit_sms">
                        <input type="hidden" name="page" value="automation_dashboard">
                        <input type="hidden" name="batch_id" value="<?= (int) $b['id'] ?>">
                        <input type="text" name="sms_code" required maxlength="6" placeholder="SMS kodu (ör. DMP2BG)"
                               autocomplete="one-time-code" pattern="[A-Za-z0-9]{6}"
                               style="width:150px;padding:6px 8px;border:1px solid #cbd5e1;border-radius:8px;font-size:13px;">
                        <button type="submit" class="btn btn-primary" style="font-size:11px;padding:6px 12px;">✅ İmzala</button>
                    </form>
                    <small style="color:#888;display:block;margin-top:4px;">Telegram'ı beklemeden kodu buradan girip imzalayabilirsin.</small>
                <?php endif; ?>
                <?php if ($signable > 0 && in_array($b['state'], ['waiting_sms_code', 'failed'], true)): ?>
                    <form method="POST" action="" style="margin-top:6px;display:inline;"
                          onsubmit="return confirm('Batch #<?= (int) $b['id'] ?> için YENİ SMS istensin mi?\n\nMevcut <?= (int) $signable ?> taslak yeniden kullanılır (kopya oluşmaz), telefonuna yeni kod gelir.');">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="automation_restart_sms">
                        <input type="hidden" name="page" value="automation_dashboard">
                        <input type="hidden" name="batch_id" value="<?= (int) $b['id'] ?>">
                        <button type="submit" class="btn" style="font-size:11px;padding:5px 10px;background:#fff7ed;border:1px solid #fed7aa;color:#9a3412;border-radius:8px;">
                            🔁 Yeni SMS iste (<?= (int) $signable ?> taslak)
                        </button>
                    </form>
                <?php endif; ?>
            </td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
<?php endif; ?>

<h3 style="margin-top:30px;color:#333;">📦 Sipariş Listesi</h3>
<form method="GET" action="" style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:12px;align-items:center;">
    <input type="hidden" name="page" value="automation_dashboard">
    <?php if ($stateFilter !== ''): ?>
        <input type="hidden" name="state" value="<?= htmlspecialchars($stateFilter) ?>">
    <?php endif; ?>
    <input type="search" name="q" value="<?= htmlspecialchars($searchQuery) ?>" placeholder="Sipariş no / paket / UUID / müşteri"
           style="min-width:280px;padding:8px 10px;border:1px solid #cbd5e1;border-radius:8px;">
    <button class="btn btn-primary" type="submit">Ara</button>
    <?php if ($searchQuery !== '' || $attentionFilter !== ''): ?>
        <a href="?page=automation_dashboard" class="btn" style="text-decoration:none;">Aramayı temizle</a>
    <?php endif; ?>
</form>
<div style="display:flex;gap:10px;flex-wrap:wrap;margin-bottom:20px;">
    <a href="?page=automation_dashboard" class="btn <?= $stateFilter === '' ? 'btn-primary' : '' ?>" style="text-decoration:none;">
        Tümü
    </a>
    <?php foreach ($stateLabels as $st => $lbl): if (empty($counts[$st])) continue; ?>
    <a href="?page=automation_dashboard&state=<?= urlencode($st) ?>" class="btn <?= $stateFilter === $st ? 'btn-primary' : '' ?>" style="text-decoration:none;">
        <?= htmlspecialchars($lbl) ?> (<?= (int) $counts[$st] ?>)
    </a>
    <?php endforeach; ?>
</div>

<?php if (empty($orders)): ?>
<p style="color:#666;">
    <?php if ($stateFilter !== ''): ?>
        Bu duruma uygun sipariş yok.
    <?php else: ?>
        Henüz işlenmiş sipariş yok. Cron job çalışınca yeni siparişler burada görünür.
    <?php endif; ?>
</p>
<?php else: ?>
<table style="width:100%;border-collapse:collapse;font-size:13px;">
    <thead>
        <tr style="background:#f5f5f5;border-bottom:2px solid #ddd;">
            <th style="padding:8px;text-align:left;">ID</th>
            <th style="padding:8px;text-align:left;">Sipariş</th>
            <th style="padding:8px;text-align:left;">Müşteri</th>
            <th style="padding:8px;text-align:right;">Tutar</th>
            <th style="padding:8px;text-align:left;">Durum</th>
            <th style="padding:8px;text-align:left;">UUID</th>
            <th style="padding:8px;text-align:left;">Güncelleme</th>
            <th style="padding:8px;text-align:left;">İşlem</th>
        </tr>
    </thead>
    <tbody>
    <?php foreach ($orders as $o): ?>
        <?php
            $isFailed = $o['state'] === 'failed';
            $isUnknown = $o['state'] === 'creation_unknown';
            $isReview = $o['state'] === 'needs_review';
            $isRejected = $o['state'] === 'rejected';
            $needsAttention = $isFailed || $isUnknown || $isReview;
            $postInvoice = $o['state'] === 'verified' && str_starts_with((string) ($o['error_message'] ?? ''), 'Trendyol paket durumu:');
            $rowBg = $isUnknown || $isReview || $postInvoice
                ? '#fff8e6'
                : ($isFailed ? '#fff5f5' : ($o['state'] === 'verified' ? '#f5fff5' : '#ffffff'));
        ?>
        <tr style="border-bottom:1px solid #eee;background:<?= $rowBg ?>;">
            <td style="padding:8px;"><?= (int) $o['id'] ?></td>
            <td style="padding:8px;">
                <code><?= htmlspecialchars($o['trendyol_order_number']) ?></code><br>
                <small style="color:#999;">Paket: <?= htmlspecialchars((string) $o['shipment_package_id']) ?></small>
            </td>
            <td style="padding:8px;"><?= htmlspecialchars($o['customer_name'] ?? '') ?></td>
            <td style="padding:8px;text-align:right;">
                <?= number_format((float) $o['total_amount'], 2, ',', '.') ?> <?= htmlspecialchars($o['currency']) ?>
            </td>
            <td style="padding:8px;">
                <?= htmlspecialchars($stateLabels[$o['state']] ?? $o['state']) ?>
                <?php if (($needsAttention || $isRejected) && !empty($o['error_message'])): ?>
                    <br><small style="color:#900;"><?= htmlspecialchars(mb_strimwidth($o['error_message'], 0, 80, '…')) ?></small>
                <?php endif; ?>
                <?php if ($isReview): ?>
                    <br><small style="color:#9a6700;font-weight:600;">Otomatik kesilmez — e-Fatura/e-İhracat veya veri eksiği.</small>
                <?php endif; ?>
                <?php if ($postInvoice): ?>
                    <br><small style="color:#9a6700;font-weight:600;"><?= htmlspecialchars((string) $o['error_message']) ?></small>
                <?php endif; ?>
            </td>
            <td style="padding:8px;">
                <?php if (!empty($o['invoice_uuid'])): ?>
                    <a href="?page=document_detail&amp;uuid=<?= rawurlencode((string) $o['invoice_uuid']) ?>&amp;signed=1"
                       style="font-size:11px;"><code><?= htmlspecialchars(substr($o['invoice_uuid'], 0, 8)) ?>…</code></a>
                <?php else: ?>
                    —
                <?php endif; ?>
            </td>
            <td style="padding:8px;font-size:11px;color:#666;"><?= htmlspecialchars($o['updated_at']) ?></td>
            <td style="padding:8px;">
                <a href="?page=automation_dashboard&detail=<?= (int) $o['id'] ?><?= $stateFilter !== '' ? '&state=' . urlencode($stateFilter) : '' ?>"
                   class="btn" style="text-decoration:none;font-size:11px;padding:4px 8px;">Detay</a>
                <?php if ($o['state'] === 'pending_approval'): ?>
                    <form method="POST" action="" style="display:inline;"
                          onsubmit="return confirm('Bu siparişi TEK BAŞINA test et?\n\nTaslak oluşturulur ve SMS gönderilir. Onay vermek istemiyorsan SMS kodunu yazma — taslak imzasız kalır ve sonra silebilirsin.');">
        <?= csrfField() ?>
                        <input type="hidden" name="action" value="automation_test_single">
                        <input type="hidden" name="page" value="automation_dashboard">
                        <input type="hidden" name="order_id" value="<?= (int) $o['id'] ?>">
                        <button type="submit" class="btn" style="font-size:11px;padding:4px 8px;background:#fc6;border-color:#fa0;" title="Sadece bu siparişi test et (yeni batch oluşur, SMS gönderilir)">⚡ Test</button>
                    </form>
                <?php endif; ?>
                <?php if ($isUnknown): ?>
                    <form method="POST" action="" style="display:inline;"
                          onsubmit="return confirm('Bu sipariş için GİB taslakları salt-okunur olarak taransın ve tam eşleşen tekil UUID yerel kayda bağlansın mı?\n\nYeni fatura oluşturulmaz. Birden fazla aday varsa işlem durur.');">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="automation_reconcile_order">
                        <input type="hidden" name="page" value="automation_dashboard">
                        <input type="hidden" name="order_id" value="<?= (int) $o['id'] ?>">
                        <input type="hidden" name="reconcile_confirm" value="1">
                        <button type="submit" class="btn"
                                style="font-size:11px;padding:4px 8px;background:#fff7ed;border:1px solid #fed7aa;color:#9a3412;"
                                title="Yeni fatura kesmeden GİB'deki tekil eşleşen taslağı bul ve bağla">GİB'de Bul</button>
                    </form>
                <?php endif; ?>
                <?php if ($isFailed): ?>
                    <form method="POST" action="" style="display:inline;">
        <?= csrfField() ?>
                        <input type="hidden" name="action" value="automation_retry_order">
                        <input type="hidden" name="page" value="automation_dashboard">
                        <input type="hidden" name="order_id" value="<?= (int) $o['id'] ?>">
                        <button type="submit" class="btn" style="font-size:11px;padding:4px 8px;">🔁</button>
                    </form>
                <?php endif; ?>
                <?php if ($o['state'] === 'pending_approval'): ?>
                    <form method="POST" action="" style="display:inline;"
                          onsubmit="return confirm('Bu sipariş Telegram/batch onayından ÇIKARILSIN mı?\n\nKesilmeyecek. Kalan siparişler Hepsini Kes ile devam eder.');">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="automation_exclude_from_batch">
                        <input type="hidden" name="page" value="automation_dashboard">
                        <input type="hidden" name="order_id" value="<?= (int) $o['id'] ?>">
                        <input type="hidden" name="exclude_reason" value="Operatör onay öncesi batch’ten çıkardı.">
                        <button type="submit" class="btn" style="font-size:11px;padding:4px 8px;" title="Onay öncesi batch’ten çıkar; diğerleri kesilir">Çıkar</button>
                    </form>
                <?php endif; ?>
            </td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
<?php endif; ?>

<?php if ($selectedDetailId > 0): ?>
<hr style="margin:30px 0;">
<h3>Detay — Sipariş #<?= (int) $selectedDetailId ?></h3>
<?php $detailOrder = $pdo ? automationFindOrderById($pdo, $selectedDetailId) : null; ?>
<?php if ($detailOrder): ?>
<table style="width:100%;border-collapse:collapse;font-size:13px;margin-bottom:15px;">
    <tr style="border-bottom:1px solid #eee;"><td style="padding:6px;width:200px;"><b>Sipariş No</b></td><td style="padding:6px;"><code><?= htmlspecialchars($detailOrder['trendyol_order_number']) ?></code></td></tr>
    <tr style="border-bottom:1px solid #eee;"><td style="padding:6px;"><b>Paket ID</b></td><td style="padding:6px;"><?= htmlspecialchars((string) $detailOrder['shipment_package_id']) ?></td></tr>
    <tr style="border-bottom:1px solid #eee;"><td style="padding:6px;"><b>Müşteri</b></td><td style="padding:6px;"><?= htmlspecialchars($detailOrder['customer_name'] ?? '') ?></td></tr>
    <tr style="border-bottom:1px solid #eee;"><td style="padding:6px;"><b>VKN/TCKN</b></td><td style="padding:6px;"><?= htmlspecialchars($detailOrder['customer_tckn'] ?? '') ?></td></tr>
    <tr style="border-bottom:1px solid #eee;"><td style="padding:6px;"><b>Tutar</b></td><td style="padding:6px;"><?= number_format((float)$detailOrder['total_amount'],2,',','.') ?> <?= htmlspecialchars($detailOrder['currency']) ?></td></tr>
    <tr style="border-bottom:1px solid #eee;"><td style="padding:6px;"><b>Durum</b></td><td style="padding:6px;"><?= htmlspecialchars($stateLabels[$detailOrder['state']] ?? $detailOrder['state']) ?></td></tr>
    <tr style="border-bottom:1px solid #eee;"><td style="padding:6px;"><b>UUID</b></td><td style="padding:6px;"><code><?= htmlspecialchars($detailOrder['invoice_uuid'] ?? '—') ?></code></td></tr>
    <tr style="border-bottom:1px solid #eee;"><td style="padding:6px;"><b>SMS Operation ID</b></td><td style="padding:6px;"><code><?= htmlspecialchars($detailOrder['sms_operation_id'] ?? '—') ?></code></td></tr>
    <tr style="border-bottom:1px solid #eee;"><td style="padding:6px;"><b>SMS denemeleri</b></td><td style="padding:6px;"><?= (int) $detailOrder['sms_attempts'] ?></td></tr>
    <tr style="border-bottom:1px solid #eee;"><td style="padding:6px;"><b>PDF</b></td><td style="padding:6px;">
        <?php if (!empty($detailOrder['pdf_path']) && !empty($detailOrder['invoice_uuid'])): ?>
            <a href="?action=download_pdf&uuid=<?= urlencode($detailOrder['invoice_uuid']) ?>" target="_blank" class="btn" style="text-decoration:none;font-size:12px;padding:4px 10px;">📄 PDF Görüntüle</a>
            <small style="color:#999;display:block;margin-top:4px;"><?= htmlspecialchars($detailOrder['pdf_path']) ?></small>
        <?php else: ?>
            —
        <?php endif; ?>
    </td></tr>
    <tr style="border-bottom:1px solid #eee;"><td style="padding:6px;"><b>Hata</b></td><td style="padding:6px;color:#900;"><?= htmlspecialchars($detailOrder['error_message'] ?? '—') ?></td></tr>
    <tr style="border-bottom:1px solid #eee;"><td style="padding:6px;"><b>Yeniden deneme sayısı</b></td><td style="padding:6px;"><?= (int) $detailOrder['retry_count'] ?></td></tr>
    <tr style="border-bottom:1px solid #eee;"><td style="padding:6px;"><b>Oluşturulma</b></td><td style="padding:6px;"><?= htmlspecialchars($detailOrder['created_at']) ?></td></tr>
</table>

<?php if (($detailOrder['state'] ?? '') === 'creation_unknown'): ?>
<div style="margin:15px 0;padding:14px;background:#fff8e6;border:1px solid #f0c36d;border-radius:8px;">
    <h4 style="margin:0 0 8px;color:#8a5a00;">GİB Taslak Uzlaştırma</h4>
    <p style="margin:0 0 10px;font-size:12px;color:#5f4b20;">
        Bu işlem yeni fatura kesmez. Boş bırakılırsa GİB'de tarih, VKN/TCKN, tutar ve sipariş numarası tam eşleşen tekil taslak aranır.
        UUID biliniyorsa doğrudan girerek aynı alanlarla iki kez salt-okunur doğrulama yapabilirsiniz.
    </p>
    <form method="POST" action="" style="display:flex;gap:8px;align-items:end;flex-wrap:wrap;"
          onsubmit="return confirm('Doğrulanan GİB taslağı bu otomasyon siparişine bağlansın mı? Yeni fatura oluşturulmayacak.');">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="automation_reconcile_order">
        <input type="hidden" name="page" value="automation_dashboard">
        <input type="hidden" name="order_id" value="<?= (int) $detailOrder['id'] ?>">
        <input type="hidden" name="reconcile_confirm" value="1">
        <label style="display:flex;flex-direction:column;gap:4px;font-size:12px;min-width:330px;">
            GİB ETTN / UUID (isteğe bağlı)
            <input type="text" name="reconcile_uuid" maxlength="36" pattern="[0-9a-fA-F-]{36}"
                   placeholder="Boş bırak: otomatik bul"
                   style="padding:7px 9px;border:1px solid #d6b35e;border-radius:6px;">
        </label>
        <button type="submit" class="btn"
                style="padding:7px 14px;background:#fff7ed;border:1px solid #d6b35e;color:#7a4b00;">
            Taslağı Doğrula ve Bağla
        </button>
    </form>
</div>
<?php endif; ?>

<h4>Olay Geçmişi</h4>
<table style="width:100%;border-collapse:collapse;font-size:12px;">
    <thead><tr style="background:#f5f5f5;border-bottom:1px solid #ddd;">
        <th style="padding:6px;text-align:left;">Zaman</th>
        <th style="padding:6px;text-align:left;">Önceki</th>
        <th style="padding:6px;text-align:left;">Yeni</th>
        <th style="padding:6px;text-align:left;">Seviye</th>
        <th style="padding:6px;text-align:left;">Mesaj</th>
    </tr></thead>
    <tbody>
    <?php foreach ($detailLogs as $log): ?>
        <tr style="border-bottom:1px solid #eee;<?= $log['level'] === 'error' ? 'background:#fff5f5;' : '' ?>">
            <td style="padding:6px;color:#666;"><?= htmlspecialchars($log['created_at']) ?></td>
            <td style="padding:6px;"><?= htmlspecialchars($log['from_state'] ?? '') ?></td>
            <td style="padding:6px;"><?= htmlspecialchars($log['to_state'] ?? '') ?></td>
            <td style="padding:6px;"><?= htmlspecialchars($log['level']) ?></td>
            <td style="padding:6px;"><?= htmlspecialchars($log['message'] ?? '') ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
<?php endif; ?>
<?php endif; ?>

<hr style="margin:30px 0;">

<h3>Kuyruk arşivi</h3>
<p style="color:#555;font-size:13px;">
    Görünümü temizler; paket/UUID çift-fatura koruması silinmez.
    Kayıt ve PDF silme <a href="?page=automation_maintenance">Ayarlar → Bakım</a> altındadır.
</p>
<form method="POST" action="" style="margin-bottom:20px;"
      onsubmit="return confirm('GİB-Trendyol kuyruğu görünümden arşivlenecek.\n\nPaket/UUID çift-fatura koruması silinmez. Devam et?');">
    <?= csrfField() ?>
    <input type="hidden" name="action" value="automation_cleanup_queue">
    <input type="hidden" name="page" value="automation_dashboard">
    <button type="submit" class="btn btn-secondary">
        🗄️ GİB-Trendyol Kuyruğunu Arşivle
    </button>
    <small style="margin-left:10px;color:#666;">İdempotency kanıtları korunur</small>
</form>

<hr style="margin:30px 0;">

<h3>Cron Job Kurulumu (cPanel)</h3>
<p style="color:#555;">
    Sunucuda otomasyonun çalışması için 2 cron job kurulmalı. cPanel → Cron Jobs bölümünden:
</p>
<table style="width:100%;border-collapse:collapse;font-size:13px;background:#f9f9f9;">
    <tr style="border-bottom:1px solid #ddd;">
        <td style="padding:10px;width:30%;"><b>Sipariş polling</b><br><small>Saat başı, çalışma saatlerinde</small></td>
        <td style="padding:10px;"><code>0 * * * * /usr/local/bin/php /home/USER/public_html/cron/automation_poll_orders.php >> /tmp/automation_poll_orders.log 2>&1</code></td>
    </tr>
    <tr style="border-bottom:1px solid #ddd;">
        <td style="padding:10px;"><b>Telegram update handler</b><br><small>Her dakika — buton tıklamaları ve SMS kodu için</small></td>
        <td style="padding:10px;"><code>* * * * * /usr/local/bin/php /home/USER/public_html/cron/automation_poll_telegram.php >> /tmp/automation_poll_telegram.log 2>&1</code></td>
    </tr>
</table>
<p style="color:#555;margin-top:10px;font-size:13px;">
    <b>Not:</b> PHP yolu sunucuya göre değişebilir (<code>/usr/bin/php</code>, <code>/usr/local/bin/php</code>, vs.). cPanel'de doğru yolu görmek için Cron Jobs sayfasının üst bilgisine bakın.
</p>
