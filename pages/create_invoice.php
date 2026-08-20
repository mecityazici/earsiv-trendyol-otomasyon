<!-- Fatura Oluşturma Formu -->
<h2 style="margin-bottom: 20px; color: #333;">Yeni Fatura Oluştur</h2>

<form method="POST" action="">
        <?= csrfField() ?>
    <input type="hidden" name="action" value="create_invoice">
    <input type="hidden" name="page" value="create_invoice">
    <input type="hidden" name="invoice_request_token" value="<?= htmlspecialchars(manualInvoiceIssueRequestToken(gibManualInvoiceAccountKey($config, $gibInvoice)), ENT_QUOTES, 'UTF-8') ?>">

    <div class="form-row">
        <div class="form-group">
            <label>Tarih *</label>
            <input type="text" name="tarih" value="<?= date('d/m/Y') ?>" required placeholder="dd/mm/yyyy">
        </div>
        <div class="form-group">
            <label>Saat</label>
            <input type="text" name="saat" value="<?= date('H:i:s') ?>" placeholder="hh:mm:ss">
        </div>
    </div>

    <h3 style="margin: 30px 0 20px 0; color: var(--brand-600);">Alıcı Bilgileri</h3>

    <div class="form-row">
        <div class="form-group">
            <label>VKN/TCKN *</label>
            <input type="text" name="vknTckn" required placeholder="11111111111">
        </div>
        <div class="form-group">
            <label>Vergi Dairesi</label>
            <input type="text" name="vergiDairesi" placeholder="Çekirge VD">
        </div>
    </div>

    <div class="form-row">
        <div class="form-group">
            <label>Alıcı Ünvan</label>
            <input type="text" name="aliciUnvan" placeholder="Şirket Adı">
        </div>
    </div>

    <div class="form-row">
        <div class="form-group">
            <label>Alıcı Adı *</label>
            <input type="text" name="aliciAdi" required placeholder="Ad">
        </div>
        <div class="form-group">
            <label>Alıcı Soyadı *</label>
            <input type="text" name="aliciSoyadi" required placeholder="Soyad">
        </div>
    </div>

    <div class="form-group">
        <label>Adres</label>
        <textarea name="adres" rows="2" placeholder="Tam adres"></textarea>
    </div>

    <div class="form-row">
        <div class="form-group">
            <label>Mahalle/Semt/İlçe *</label>
            <input type="text" name="mahalleSemtIlce" required placeholder="Nilüfer">
        </div>
        <div class="form-group">
            <label>Şehir *</label>
            <input type="text" name="sehir" value="Bursa" required>
        </div>
        <div class="form-group">
            <label>Ülke *</label>
            <input type="text" name="ulke" value="Türkiye" required>
        </div>
    </div>

    <div class="items-section">
        <h3 style="margin-bottom: 20px; color: var(--brand-600);">Mal/Hizmet Listesi</h3>
        <div id="items-container">
            <div class="item-row">
                <h4>Ürün/Hizmet 1</h4>
                <div class="form-row">
                    <div class="form-group">
                        <label>Mal/Hizmet *</label>
                        <input type="text" name="malHizmet[]" required placeholder="Ürün/Hizmet adı">
                    </div>
                    <div class="form-group">
                        <label>Miktar *</label>
                        <input type="number" name="miktar[]" step="0.01" value="1" required>
                    </div>
                    <div class="form-group">
                        <label>Birim Fiyat *</label>
                        <input type="number" name="birimFiyat[]" step="0.01" required>
                    </div>
                    <div class="form-group">
                        <label>KDV Oranı (%) *</label>
                        <input type="number" name="kdvOrani[]" value="18" required>
                    </div>
                    <div class="form-group">
                        <label>İskonto Oranı (%)</label>
                        <input type="number" name="iskontoOrani[]" value="0" step="0.01">
                    </div>
                </div>
            </div>
        </div>
        <button type="button" class="btn-add" onclick="addItem()">+ Yeni Ürün/Hizmet Ekle</button>
    </div>

    <div style="margin-top: 30px;">
        <button type="submit" class="btn btn-primary">Faturayı Oluştur</button>
    </div>
</form>
