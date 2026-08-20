<h2 style="margin-bottom: 20px; color: #333;">Trendyol API Ayarları</h2>
<p style="margin-bottom: 15px; color: #555;">
    Bu bilgiler MySQL veritabanında saklanır ve kalıcıdır.
</p>

<form method="POST" action="">
        <?= csrfField() ?>
    <input type="hidden" name="action" value="trendyol_save">
    <input type="hidden" name="page" value="trendyol_settings">

    <div class="form-row">
        <div class="form-group">
            <label>Base URL</label>
            <select name="tr_base_url">
                <option value="https://apigw.trendyol.com" <?= ($config['trendyol']['baseUrl'] ?? '') === 'https://apigw.trendyol.com' ? 'selected' : '' ?>>PROD</option>
                <option value="https://stageapigw.trendyol.com" <?= ($config['trendyol']['baseUrl'] ?? '') === 'https://stageapigw.trendyol.com' ? 'selected' : '' ?>>STAGE</option>
            </select>
        </div>
        <div class="form-group">
            <label>Seller ID *</label>
            <input type="text" name="tr_seller_id" value="<?= htmlspecialchars($config['trendyol']['sellerId'] ?? '') ?>" required>
        </div>
    </div>

    <div class="form-row">
        <div class="form-group">
            <label>API Key *</label>
            <input type="password" name="tr_api_key" value="<?= htmlspecialchars($config['trendyol']['apiKey'] ?? '') ?>" required autocomplete="new-password">
        </div>
        <div class="form-group">
            <label>API Secret *</label>
            <input type="password" name="tr_api_secret" value="<?= htmlspecialchars($config['trendyol']['apiSecret'] ?? '') ?>" required autocomplete="new-password">
        </div>
    </div>

    <div class="form-row">
        <div class="form-group">
            <label>User Agent</label>
            <input type="text" name="tr_user_agent" value="<?= htmlspecialchars($config['trendyol']['userAgent'] ?? '') ?>" placeholder="2738 - SelfIntegration">
            <small>Biçim: SellerId - SelfIntegration veya SellerId - EntegratorAdi (en fazla 30 harf/rakam).</small>
        </div>
    </div>

    <button class="btn btn-primary" type="submit">Ayarları Kaydet</button>
</form>
