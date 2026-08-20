<?php
    $htmlUuidInput = $_POST['doc_uuid'] ?? $_GET['uuid'] ?? '';
    $htmlUuid = is_string($htmlUuidInput) ? $htmlUuidInput : '';
    $selectedSignedInput = $_POST['doc_signed'] ?? $_GET['signed'] ?? '';
    $selectedSigned = is_string($selectedSignedInput) ? $selectedSignedInput : '';
    if (!in_array($selectedSigned, ['0', '1'], true)) {
        $selectedSigned = '';
    }
?>
<h2 style="margin-bottom: 20px; color: #333;">Belge HTML Çıktısı</h2>
<form method="POST" action="">
        <?= csrfField() ?>
    <input type="hidden" name="action" value="get_html">
    <input type="hidden" name="page" value="document_html">
    <div class="form-row">
        <input type="hidden" name="doc_type" value="invoice">
        <div class="form-group">
            <label for="document-html-uuid">UUID (ETTN) *</label>
            <input id="document-html-uuid" type="text" name="doc_uuid" required maxlength="36" pattern="[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}" spellcheck="false" value="<?= htmlspecialchars($htmlUuid, ENT_QUOTES, 'UTF-8') ?>">
        </div>
        <div class="form-group">
            <label for="document-html-signed">Onay Durumu</label>
            <select id="document-html-signed" name="doc_signed" required>
                <option value="" <?= $selectedSigned === '' ? 'selected' : '' ?> disabled>Seçiniz</option>
                <option value="1" <?= $selectedSigned === '1' ? 'selected' : '' ?>>Onaylandı</option>
                <option value="0" <?= $selectedSigned === '0' ? 'selected' : '' ?>>Onaylanmadı</option>
            </select>
        </div>
    </div>
    <button class="btn btn-primary" type="submit">HTML Getir</button>
</form>
