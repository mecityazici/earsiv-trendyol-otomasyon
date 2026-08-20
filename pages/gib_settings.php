<?php
    $mode = (string) ($config['mode'] ?? 'test');
    $username = (string) ($config['username'] ?? '');
    $hasPassword = ((string) ($config['password'] ?? '')) !== '';
    $isConnected = isset($gibInvoice) && $gibInvoice && method_exists($gibInvoice, 'getToken') && $gibInvoice->getToken() !== '';
    $loginErr = (string) (($loginErrors['invoice'] ?? '') ?: '');
?>

<h2 style="margin-bottom: 20px; color: #333;">GİB Ayarları</h2>
<p style="margin-bottom: 15px; color: #555;">
    GİB e-Arşiv bağlantı ayarlarını burada yönetebilirsiniz. Ayarlar MySQL veritabanında saklanır.
    <strong>PROD</strong> mod seçildiğinde gerçek kullanıcı kodu/parola ile giriş yapılır.
</p>

<div class="filter-section">
    <h4>🔌 Bağlantı Durumu</h4>
    <div style="display:flex;gap:12px;align-items:center;flex-wrap:wrap;">
        <?php if ($isConnected): ?>
            <span style="display:inline-flex;align-items:center;gap:8px;background:#e9f7ef;color:#1e7e34;border:1px solid #c3e6cb;padding:8px 12px;border-radius:999px;font-weight:700;">
                AKTİF
            </span>
        <?php else: ?>
            <span style="display:inline-flex;align-items:center;gap:8px;background:#fbeaea;color:#b21f2d;border:1px solid #f5c6cb;padding:8px 12px;border-radius:999px;font-weight:700;">
                PASİF
            </span>
        <?php endif; ?>
        <span style="color:#6c757d;">
            Mod: <strong><?= htmlspecialchars(strtoupper($mode)) ?></strong>
            <?php if ($mode === 'prod'): ?>
                | Kullanıcı: <strong><?= htmlspecialchars($username ?: '—') ?></strong>
            <?php else: ?>
                | Test modunda kullanıcı/parola GİB tarafından önerilebilir ve oturumda sabitlenir.
            <?php endif; ?>
        </span>
    </div>
    <?php if (!$isConnected): ?>
        <div style="margin-top:10px;color:#b21f2d;">
            <?= htmlspecialchars($loginErr !== '' ? $loginErr : 'Henüz bağlantı kurulamadı (veya giriş denenmedi).') ?>
        </div>
    <?php endif; ?>
</div>

<form method="POST" action="">
        <?= csrfField() ?>
    <input type="hidden" name="action" value="gib_save">
    <input type="hidden" name="page" value="gib_settings">

    <div class="filter-section">
        <h4>⚙️ Ayarlar</h4>
        <div class="filter-grid">
            <div class="filter-group">
                <label>Mod</label>
                <select name="gi_mode">
                    <option value="test" <?= $mode === 'test' ? 'selected' : '' ?>>TEST</option>
                    <option value="prod" <?= $mode === 'prod' ? 'selected' : '' ?>>PROD</option>
                </select>
                <small style="color:#6c757d;">
                    PROD seçerseniz gerçek kullanıcı kodu/parola ile giriş yapılır.
                </small>
            </div>

            <div class="filter-group">
                <label>GİB Kullanıcı Kodu (PROD)</label>
                <input type="text" name="gi_username" value="<?= htmlspecialchars($username) ?>" placeholder="Örn: 1234567890">
                <small style="color:#6c757d;">Boş bırakırsanız mevcut değer korunur.</small>
            </div>

            <div class="filter-group">
                <label>GİB Parola (PROD)</label>
                <input type="password" name="gi_password" value="" placeholder="<?= $hasPassword ? '•••••••• (kayıtlı)' : 'Parola' ?>">
                <small style="color:#6c757d;">Güvenlik için parola ekranda gösterilmez. Boş bırakırsanız mevcut değer korunur.</small>
            </div>
        </div>

        <div class="filter-actions" style="margin-top:15px;">
            <button class="btn btn-primary" type="submit">💾 Ayarları Kaydet & Bağlantıyı Kontrol Et</button>
        </div>
        <small style="color:#6c757d;display:block;margin-top:10px;">
            Not: Parola veritabanında saklanır. Bu proje yerel (XAMPP) kullanım içindir; sunucuya açılacaksa ek güvenlik önlemleri önerilir.
        </small>
    </div>
</form>

