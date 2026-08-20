<?php
$csrf = authCsrfToken();
?>
<div style="max-width:420px;margin:80px auto;padding:30px;background:#fff;border:1px solid #ddd;border-radius:8px;box-shadow:0 2px 6px rgba(0,0,0,0.08);">
    <h2 style="margin-top:0;text-align:center;color:#333;">🔐 Giriş</h2>
    <p style="color:#666;text-align:center;font-size:13px;margin-bottom:25px;">
        Fatura otomasyon paneline erişmek için giriş yap.
    </p>

    <form method="POST" action="">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="do_login">

        <div class="form-group" style="margin-bottom:15px;">
            <label style="display:block;margin-bottom:5px;font-weight:600;">Kullanıcı Adı</label>
            <input type="text" name="username" required autofocus
                   autocomplete="username"
                   style="width:100%;padding:10px;border:1px solid #ccc;border-radius:4px;box-sizing:border-box;">
        </div>

        <div class="form-group" style="margin-bottom:20px;">
            <label style="display:block;margin-bottom:5px;font-weight:600;">Parola</label>
            <input type="password" name="password" required
                   autocomplete="current-password"
                   style="width:100%;padding:10px;border:1px solid #ccc;border-radius:4px;box-sizing:border-box;">
        </div>

        <button type="submit" class="btn btn-primary" style="width:100%;padding:12px;font-size:15px;">
            Giriş Yap
        </button>
    </form>
</div>
