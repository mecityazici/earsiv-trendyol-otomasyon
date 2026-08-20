<h2 style="margin-bottom: 20px; color: #333;">Belge Silme</h2>
<form method="POST" action="">
        <?= csrfField() ?>
    <input type="hidden" name="action" value="delete_draft">
    <input type="hidden" name="page" value="delete_document">
    <div class="form-row">
        <input type="hidden" name="doc_type" value="invoice">
        <div class="form-group">
            <label>UUID Listesi *</label>
            <textarea name="delete_uuids" rows="3" required placeholder="uuid1, uuid2, uuid3"><?= htmlspecialchars((string) ($_GET['uuid'] ?? ''), ENT_QUOTES, 'UTF-8') ?></textarea>
        </div>
        <div class="form-group">
            <label>Belirsiz Trendyol kaydı eşlemesi (isteğe bağlı)</label>
            <textarea name="delete_package_links" rows="3" placeholder="uuid=shipmentPackageId"></textarea>
            <small>
                Yalnız “taslak sonucu belirsiz” kaydında yerel UUID yoksa kullanın.
                Her satıra GİB portalında bulduğunuz UUID ile ilgili paket ID’sini
                <code>UUID=shipmentPackageId</code> biçiminde yazın. Aktif otomasyon taslakları silinmez.
            </small>
        </div>
        <div class="form-group">
            <label>Belirsiz manuel fatura eşlemesi (isteğe bağlı)</label>
            <textarea name="delete_manual_links" rows="3" placeholder="uuid=requestToken"></textarea>
            <small>
                Yalnız normal fatura formunda sonucu belirsiz kalan işlem için kullanın.
                Hata mesajındaki uzlaştırma anahtarını GİB portalında bulduğunuz UUID ile
                <code>UUID=requestToken</code> biçiminde eşleştirin. Aktif işlemler silinmez.
            </small>
        </div>
    </div>
    <div class="form-group">
        <label>Silme Nedeni</label>
        <input type="text" name="delete_reason" value="Hatalı İşlem">
    </div>
    <button class="btn btn-primary" type="submit">Sil</button>
</form>
