<h2 style="margin-bottom: 16px; color: #333;">Bakım</h2>
<p style="color:#555;font-size:13px;margin-bottom:16px;">
    Bu işlemler geri alınamaz. Onay kutusuna <code>SIL</code> yazmadan kayıt veya PDF silinmez.
    Otomasyon ayarları (bot token, GİB/Trendyol) etkilenmez. Çift-fatura kanıtı ayrıdır.
</p>

<div style="display:flex;gap:16px;flex-wrap:wrap;background:#fff5f5;border:1px solid #f99;padding:16px;border-radius:8px;">
    <form method="POST" action="" style="min-width:280px;"
          onsubmit="return confirm('TÜM otomasyon kayıtları silinecek. SIL yazdığınızı doğrulayın.');">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="automation_cleanup_records">
        <input type="hidden" name="page" value="automation_maintenance">
        <h4 style="margin:0 0 8px;">Otomasyon kayıtlarını sil</h4>
        <p style="font-size:12px;color:#666;">orders + batches + log. Aktif/belirsiz kayıt varken durur.</p>
        <label style="display:block;font-size:12px;margin:8px 0;">Onay
            <input type="text" name="confirm_text" placeholder="SIL" required
                   style="display:block;margin-top:4px;padding:6px 8px;width:120px;">
        </label>
        <button type="submit" class="btn" style="background:#e44;color:#fff;border:none;padding:8px 16px;">
            Kayıtları sil
        </button>
    </form>

    <form method="POST" action="" style="min-width:280px;"
          onsubmit="return confirm('downloads/gib_pdfs altındaki dosyalar silinecek.');">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="automation_cleanup_pdfs">
        <input type="hidden" name="page" value="automation_maintenance">
        <h4 style="margin:0 0 8px;">Yerel PDF/HTML/ZIP sil</h4>
        <p style="font-size:12px;color:#666;">downloads/gib_pdfs/</p>
        <label style="display:block;font-size:12px;margin:8px 0;">Onay
            <input type="text" name="confirm_text" placeholder="SIL" required
                   style="display:block;margin-top:4px;padding:6px 8px;width:120px;">
        </label>
        <button type="submit" class="btn" style="background:#e44;color:#fff;border:none;padding:8px 16px;">
            PDF’leri sil
        </button>
    </form>
</div>

<p style="margin-top:18px;font-size:13px;">
    <a href="?page=automation_dashboard">Dashboard’a dön</a>
    — kuyruk arşivi orada (idempotency korunur).
</p>
