<?php
    $detailUuidInput = $_POST['doc_uuid'] ?? $_GET['uuid'] ?? '';
    $detailUuid = is_string($detailUuidInput) ? $detailUuidInput : '';
    $detailSignedInput = $_POST['doc_signed'] ?? $_GET['signed'] ?? '';
    $detailSigned = is_string($detailSignedInput) ? $detailSignedInput : '';
    if (!in_array($detailSigned, ['0', '1'], true)) {
        $detailSigned = '';
    }
?>
<h2 style="margin-bottom: 20px; color: #333;">Belge Detayı</h2>
<form method="POST" action="">
        <?= csrfField() ?>
    <input type="hidden" name="action" value="get_document">
    <input type="hidden" name="page" value="document_detail">
    <div class="form-row">
        <input type="hidden" name="doc_type" value="invoice">
        <div class="form-group">
            <label for="document-detail-uuid">UUID (ETTN) *</label>
            <input id="document-detail-uuid" type="text" name="doc_uuid" required maxlength="36" pattern="[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}" spellcheck="false" value="<?= htmlspecialchars($detailUuid, ENT_QUOTES, 'UTF-8') ?>">
        </div>
        <div class="form-group">
            <label for="document-detail-signed">Onay Durumu (HTML alternatifi için)</label>
            <select id="document-detail-signed" name="doc_signed" required>
                <option value="" <?= $detailSigned === '' ? 'selected' : '' ?> disabled>Seçiniz</option>
                <option value="0" <?= $detailSigned === '0' ? 'selected' : '' ?>>Onaylanmadı</option>
                <option value="1" <?= $detailSigned === '1' ? 'selected' : '' ?>>Onaylandı</option>
            </select>
        </div>
    </div>
    <button class="btn btn-primary" type="submit">Belgeyi Getir</button>
</form>

<?php if (trim($detailUuid) !== '' && $detailSigned !== ''): ?>
    <p style="margin-top:12px;color:var(--muted);font-size:13px;">
        GİB bazı belgelerin düzenleme detayını döndürmeyebilir. Böyle bir durumda belgenin
        okunabilir görünümünü <a href="?page=document_html&amp;uuid=<?= rawurlencode($detailUuid) ?>&amp;signed=<?= $detailSigned ?>">HTML Çıktı</a>
        ekranından alabilirsiniz.
    </p>
<?php endif; ?>
