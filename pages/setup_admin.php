<?php
// Bu sayfa SADECE admin_users bos iken acilir (authGate bunu garanti eder).
$csrf = authCsrfToken();
?>
<div style="max-width:480px;margin:60px auto;padding:30px;background:#fff;border:1px solid #ddd;border-radius:8px;box-shadow:0 2px 6px rgba(0,0,0,0.08);">
    <h2 style="margin-top:0;color:#333;">🛡️ İlk Kurulum — Admin Hesabı Oluştur</h2>
    <p style="color:#555;line-height:1.5;">
        Bu sistem henüz hiç kullanıcı içermiyor. <b>İlk admin hesabını şimdi belirle.</b>
        Bu kullanıcı tüm uygulamaya erişebilecek tek hesap olacak.
    </p>

    <form method="POST" action="">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="do_setup_admin">

        <div class="form-group" style="margin-bottom:15px;">
            <label style="display:block;margin-bottom:5px;font-weight:600;">Kullanıcı Adı</label>
            <input type="text" name="username" required minlength="3" maxlength="64"
                   autocomplete="username"
                   style="width:100%;padding:10px;border:1px solid #ccc;border-radius:4px;box-sizing:border-box;"
                   placeholder="örn: mecit">
        </div>

        <div class="form-group" style="margin-bottom:15px;">
            <label style="display:block;margin-bottom:5px;font-weight:600;">Parola</label>
            <input type="password" name="password" required minlength="8"
                   autocomplete="new-password"
                   style="width:100%;padding:10px;border:1px solid #ccc;border-radius:4px;box-sizing:border-box;"
                   placeholder="En az 8 karakter">
        </div>

        <div class="form-group" style="margin-bottom:20px;">
            <label style="display:block;margin-bottom:5px;font-weight:600;">Parola (Tekrar)</label>
            <input type="password" name="password_confirm" required minlength="8"
                   autocomplete="new-password"
                   style="width:100%;padding:10px;border:1px solid #ccc;border-radius:4px;box-sizing:border-box;">
        </div>

        <button type="submit" class="btn btn-primary" style="width:100%;padding:12px;font-size:15px;">
            Admin Hesabını Oluştur
        </button>
    </form>

    <p style="margin-top:20px;color:#888;font-size:13px;line-height:1.5;">
        ⚠️ <b>Önemli:</b> Bu sayfa sadece kurulumda görünür. Admin oluşturulduktan sonra erişilemez.
        Parolanı bir parola yöneticisinde sakla — kaybedersen sunucuda DB'den manuel sıfırlaman gerekir.
    </p>
</div>
