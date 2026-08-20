<h2 style="margin-bottom: 20px; color: #333;">Belge İndirme</h2>
<form method="POST" action="" style="margin-bottom: 20px;">
        <?= csrfField() ?>
    <input type="hidden" name="action" value="get_download_url">
    <input type="hidden" name="page" value="document_download">
    <div class="form-row">
        <input type="hidden" name="doc_type" value="invoice">
        <div class="form-group">
            <label>UUID (ETTN) *</label>
            <input type="text" name="doc_uuid" required value="<?= htmlspecialchars((string) ($_GET['uuid'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
        </div>
        <div class="form-group">
            <label>Onay Durumu</label>
            <select name="doc_signed">
                <option value="1">Onaylandı</option>
                <option value="0">Onaylanmadı</option>
            </select>
        </div>
    </div>
    <button class="btn btn-primary" type="submit">İndirme URL Al</button>
</form>

<h3 style="margin: 20px 0; color: var(--brand-600);">Belgeyi Diske Kaydet</h3>
<form method="POST" action="">
        <?= csrfField() ?>
    <input type="hidden" name="action" value="save_to_disk">
    <input type="hidden" name="page" value="document_download">
    <div class="form-row">
        <input type="hidden" name="doc_type" value="invoice">
        <div class="form-group">
            <label>UUID (ETTN) *</label>
            <input type="text" name="doc_uuid" required>
        </div>
        <div class="form-group">
            <label>Kaydetme Dizini (opsiyonel)</label>
            <input type="text" name="save_dir" placeholder="C:\xampp\htdocs\fatura-master\downloads">
        </div>
        <div class="form-group">
            <label>Dosya Adı (opsiyonel)</label>
            <input type="text" name="save_file" placeholder="belge_001">
        </div>
    </div>
    <button class="btn btn-primary" type="submit">Diske Kaydet</button>
</form>

<?php
    $qErr = null;
    $queueRows = listGibTrendyolInvoiceQueue($dbConfig, ['only_pending' => false], 200, $qErr);
?>

<div class="filter-section" style="margin-top: 24px;">
    <h4>📥 Trendyol PDF Kuyruğu (İmza Sonrası)</h4>
    <p style="margin:8px 0;color:var(--muted);font-size:13px;">
        Trendyol paketlerinden fatura oluşturduğunuzda UUID’ler otomatik kaydedilir.
        SMS onayı / imza tamamlandıktan sonra buradan <strong>imzalı PDF</strong> olarak toplu indirebilirsiniz.
    </p>

    <form method="POST" action="">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="gib_bulk_download_trendyol_pdfs">
        <input type="hidden" name="page" value="document_download">

        <div class="filter-grid">
            <div class="filter-group">
                <label>Onay Durumu</label>
                <select name="bulk_signed">
                    <option value="1" selected>Onaylandı (İmzalı)</option>
                    <option value="0">Onaylanmadı (Taslak/İmzasız)</option>
                </select>
            </div>
            <div class="filter-group">
                <label>Sadece İndirilmeyenler</label>
                <select name="bulk_only_pending">
                    <option value="1" selected>Evet</option>
                    <option value="0">Hayır (Hepsi)</option>
                </select>
            </div>
            <div class="filter-group">
                <label>Limit</label>
                <input type="number" name="bulk_limit" value="200" min="1" max="2000">
            </div>
            <div class="filter-group" style="grid-column: span 2;">
                <label>PDF Kayıt Dizini</label>
                <input type="text" name="bulk_pdf_dir" value="<?= htmlspecialchars(__DIR__ . '/../downloads/gib_pdfs') ?>">
                <small style="color:var(--muted);">Dosyalar <strong>paketNo.pdf</strong> olarak kaydedilir.</small>
            </div>
        </div>

        <div class="filter-actions" style="margin-top:12px;display:flex;gap:10px;flex-wrap:wrap;">
            <button class="btn btn-primary" type="submit">📦 Toplu PDF İndir</button>
        </div>
    </form>

    <form method="POST" action="" onsubmit="return confirm('İndirilen kuyruk kayıtları görünümden arşivlenecek. Paket/UUID koruması ve PDF dosyaları korunur. Devam edilsin mi?');" style="margin-top:10px;">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="gib_clear_downloaded_trendyol_queue">
        <input type="hidden" name="page" value="document_download">
        <button class="btn btn-secondary" type="submit">🗄️ İndirilenleri Arşivle</button>
    </form>

    <?php if ($qErr): ?>
        <div style="margin-top:12px;color:var(--danger-fg);">
            Kuyruk okunamadı: <?= htmlspecialchars($qErr) ?>
        </div>
    <?php endif; ?>

    <?php if (!$qErr): ?>
        <?php if (empty($queueRows)): ?>
            <div style="margin-top:12px;color:var(--muted);">Kuyrukta kayıt yok.</div>
        <?php else: ?>
            <div class="table-wrap" style="margin-top:12px;">
                <table>
                    <thead>
                        <tr>
                            <th style="width:160px;">Paket No</th>
                            <th style="width:320px;">UUID (ETTN)</th>
                            <th style="width:120px;">Durum</th>
                            <th style="width:220px;">Oluşturma</th>
                            <th style="width:220px;">İndirildi</th>
                            <th>Son Hata</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($queueRows as $r): ?>
                            <?php
                                $pkg = (string) ($r['shipment_package_id'] ?? '');
                                $uuid = (string) ($r['uuid'] ?? '');
                                $createdAt = (string) ($r['created_at'] ?? '');
                                $downloadedAt = (string) ($r['downloaded_at'] ?? '');
                                $signed = (int) ($r['signed'] ?? 0);
                                $lastErr = (string) ($r['last_error'] ?? '');
                                $statusLabel = $downloadedAt ? 'İndirildi' : 'Bekliyor';
                                $badgeClass = $downloadedAt ? 'badge-success' : 'badge-warning';
                            ?>
                            <tr>
                                <td><strong><?= htmlspecialchars($pkg ?: '—') ?></strong></td>
                                <td style="font-family:monospace;"><?= htmlspecialchars($uuid) ?></td>
                                <td><span class="badge <?= $badgeClass ?>"><?= htmlspecialchars($statusLabel) ?></span></td>
                                <td><?= htmlspecialchars($createdAt ?: '—') ?></td>
                                <td><?= htmlspecialchars($downloadedAt ?: '—') ?></td>
                                <td style="color:<?= $lastErr ? 'var(--danger-fg)' : 'var(--muted)' ?>;"><?= htmlspecialchars($lastErr ?: '—') ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <small style="display:block;margin-top:8px;color:var(--muted);">
                Not: İmzalı indirme seçiliyse ama belge henüz onaylanmadıysa indirme başarısız olur; SMS/onaydan sonra tekrar deneyin.
            </small>
        <?php endif; ?>
    <?php endif; ?>
</div>
