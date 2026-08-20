<?php
    $pdfDir = __DIR__ . '/../downloads/gib_pdfs';
    $pdfDirReal = realpath($pdfDir) ?: $pdfDir;
    $pdfFiles = [];
    if (is_dir($pdfDirReal)) {
        $pdfFiles = glob(rtrim($pdfDirReal, "\\/") . DIRECTORY_SEPARATOR . '*.pdf') ?: [];
        usort($pdfFiles, static function ($a, $b) {
            return (@filemtime($b) ?: 0) <=> (@filemtime($a) ?: 0);
        });
    }
?>
<h2 style="margin-bottom: 20px; color: #333;">Trendyol Fatura Dosyası Gönder</h2>
<p style="margin-bottom: 15px; color: #555;">
    Trendyol’a paket bazlı fatura dosyası (PDF) yüklemek için kullanılır. Dosya boyutu 10MB sınırını aşmamalıdır.
    Bu sayfa otomatik olarak <strong>GİB PDF indirilen</strong> klasöründeki <strong>paketNo.pdf</strong> dosyalarını listeler.
</p>

<form method="POST" action="" id="tr-invoice-file-form">
        <?= csrfField() ?>
    <input type="hidden" name="action" id="tr_file_action" value="trendyol_upload_invoice_files">
    <input type="hidden" name="page" value="trendyol_invoice_files">
    <input type="hidden" name="tr_source_dir" value="<?= htmlspecialchars($pdfDirReal) ?>">

    <div class="filter-section">
        <h4>📁 Ayarlar</h4>
        <div class="filter-grid">
            <div class="filter-group">
                <label>Ortam</label>
                <select name="tr_invoice_base_url">
                    <?php $currentBaseUrl = rtrim((string) ($config['trendyol']['baseUrl'] ?? ''), '/'); ?>
                    <option value="https://apigw.trendyol.com" <?= $currentBaseUrl === 'https://apigw.trendyol.com' ? 'selected' : '' ?>>PROD (apigw.trendyol.com)</option>
                    <option value="https://stageapigw.trendyol.com" <?= $currentBaseUrl === 'https://stageapigw.trendyol.com' ? 'selected' : '' ?>>STAGE (stageapigw.trendyol.com)</option>
                </select>
                <small style="color:#6c757d;">Varsayılan seçim veritabanındaki Trendyol ayarından gelir.</small>
            </div>
            <div class="filter-group">
                <label>Seller ID (DB)</label>
                <input type="text" value="<?= htmlspecialchars((string) ($config['trendyol']['sellerId'] ?? '')) ?>" readonly>
            </div>
            <div class="filter-group">
                <label>User Agent (DB)</label>
                <input type="text" value="<?= htmlspecialchars((string) ($config['trendyol']['userAgent'] ?? '')) ?>" readonly>
            </div>
            <div class="filter-group" style="grid-column: span 2;">
                <label>PDF Dizini</label>
                <input type="text" value="<?= htmlspecialchars($pdfDirReal) ?>" readonly>
                <small style="color:#6c757d;">Bu dizindeki paketNo.pdf dosyaları listelenir.</small>
            </div>
        </div>
        <small style="color:#6c757d;display:block;margin-top:8px;">
            Not: Bu proje XAMPP üzerinde çalıştığı için dizin bilgisayarınızın içindedir.
        </small>
    </div>

    <div class="filter-section">
        <h4>🧾 Bulunan PDF’ler</h4>
        <?php if (empty($pdfFiles)): ?>
            <p style="margin:10px 0;color:#6c757d;">Bu dizinde PDF bulunamadı: <code><?= htmlspecialchars($pdfDirReal) ?></code></p>
        <?php else: ?>
            <div style="display:flex;gap:12px;align-items:center;justify-content:space-between;margin-bottom:12px;flex-wrap:wrap;">
                <div style="display:flex;gap:12px;align-items:center;flex-wrap:wrap;">
                    <label style="display:flex;gap:8px;align-items:center;cursor:pointer;">
                        <input type="checkbox" id="selectAllFiles"> Tümünü seç
                    </label>
                    <span style="color:#6c757d;font-size:13px;">
                        Toplam: <strong><?= (int) count($pdfFiles) ?></strong> • Seçili: <strong id="selectedFileCount">0</strong>
                    </span>
                </div>
                <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;">
                    <input type="text" id="fileSearch" placeholder="Paket no / dosya ara..."
                           style="min-width:260px;padding:10px 12px;border:1px solid var(--border);border-radius:12px;">
                    <button class="btn btn-primary" type="submit"
                            onclick="document.getElementById('tr_file_action').value='trendyol_upload_invoice_files'">
                        📤 Trendyol’a Gönder
                    </button>
                    <button class="btn btn-secondary" type="submit"
                            onclick="return confirmDeleteSelectedPdfs();">
                        🗑️ Seçilen PDF’leri Sil
                    </button>
                </div>
            </div>
            <div class="table-wrap">
                <table id="invoiceFilesTable">
                    <thead>
                        <tr>
                            <th style="width:60px;">Seç</th>
                            <th style="width:180px;">Paket No</th>
                            <th style="width:260px;">Dosya</th>
                            <th style="width:120px;">Boyut</th>
                            <th style="width:180px;">Tarih</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($pdfFiles as $path): ?>
                            <?php
                                $base = basename($path);
                                $pkgNo = pathinfo($base, PATHINFO_FILENAME);
                                $size = (int) (@filesize($path) ?: 0);
                                $mtime = (int) (@filemtime($path) ?: 0);
                                $dt = $mtime ? (new DateTimeImmutable('@' . $mtime))->setTimezone(new DateTimeZone('Europe/Istanbul'))->format('d/m/Y H:i') : '-';
                            ?>
                            <tr class="file-row" data-hay="<?= htmlspecialchars(strtolower($pkgNo . ' ' . $base)) ?>">
                                <td><input type="checkbox" class="file-checkbox" name="files[]" value="<?= htmlspecialchars($base) ?>"></td>
                                <td><strong><?= htmlspecialchars($pkgNo) ?></strong></td>
                                <td style="font-family:monospace;"><?= htmlspecialchars($base) ?></td>
                                <td><?= htmlspecialchars(number_format($size / 1024, 0, ',', '.')) ?> KB</td>
                                <td><?= htmlspecialchars($dt) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</form>

<script>
document.getElementById('selectAllFiles')?.addEventListener('change', (e) => {
    const checked = e.target.checked;
    document.querySelectorAll('.file-checkbox').forEach(cb => cb.checked = checked);
    updateSelectedFileCount();
});

function updateSelectedFileCount() {
    const el = document.getElementById('selectedFileCount');
    if (!el) return;
    el.textContent = String(document.querySelectorAll('.file-checkbox:checked').length);
}

document.querySelectorAll('.file-checkbox').forEach(cb => {
    cb.addEventListener('change', updateSelectedFileCount);
});

function confirmDeleteSelectedPdfs() {
    const checked = Array.from(document.querySelectorAll('.file-checkbox:checked'));
    if (checked.length === 0) {
        alert('Lütfen silmek için en az bir PDF seçin.');
        return false;
    }
    document.getElementById('tr_file_action').value = 'trendyol_delete_invoice_files';
    return confirm('Seçilen ' + checked.length + ' PDF dosyasını yerelden silmek istiyor musunuz? Bu işlem geri alınamaz.');
}

// Quick search filter (packageNo / filename)
document.getElementById('fileSearch')?.addEventListener('input', (e) => {
    const q = String(e.target.value || '').trim().toLowerCase();
    document.querySelectorAll('#invoiceFilesTable tbody .file-row').forEach(tr => {
        const hay = tr.dataset.hay || '';
        tr.style.display = (!q || hay.includes(q)) ? '' : 'none';
    });
});

updateSelectedFileCount();
</script>
