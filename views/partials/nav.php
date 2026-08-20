<div class="nav">
    <?php
        $navLeft = [
            'automation_dashboard' => 'Otomasyon',
            'trendyol_orders' => 'Paketler',
            'list_documents' => 'Belgeler',
            'sms_sign' => 'SMS',
        ];

        $settingsItems = [
            'automation_settings' => 'Otomasyon Ayarları',
            'gib_settings' => 'GİB Ayarları',
            'trendyol_settings' => 'Trendyol Ayarları',
            'automation_maintenance' => 'Bakım',
        ];

        $otherItems = [
            'create_invoice' => 'Fatura Oluştur',
            'trendyol_invoice_files' => 'Trendyol Fatura Dosyası',
        ];

        $trendyolPages = [
            'trendyol_orders',
            'trendyol_invoice_files',
            'trendyol_settings',
        ];

        $automationPages = [
            'automation_dashboard',
            'automation_settings',
            'automation_maintenance',
        ];

        $otherActive = in_array($page, array_keys($otherItems), true);
        $settingsActive = in_array($page, array_keys($settingsItems), true);
    ?>

    <div class="nav-left">
        <?php foreach ($navLeft as $key => $label): ?>
            <?php
                $isActive = $page === $key;
                $catClass = in_array($key, $trendyolPages, true) ? 'nav-trendyol'
                          : (in_array($key, $automationPages, true) ? 'nav-automation' : 'nav-gib');
                $cls = trim(($isActive ? 'active ' : '') . $catClass);
            ?>
            <a href="?page=<?= htmlspecialchars($key) ?>" class="<?= htmlspecialchars($cls) ?>"><?= htmlspecialchars($label) ?></a>
        <?php endforeach; ?>

        <details class="nav-dropdown" <?= $otherActive ? 'open' : '' ?>>
            <summary class="<?= $otherActive ? 'active' : '' ?>">Diğer</summary>
            <div class="dropdown-menu">
                <?php foreach ($otherItems as $key => $label): ?>
                    <?php
                        $isActive = $page === $key;
                        $catClass = in_array($key, $trendyolPages, true) ? 'nav-trendyol'
                          : (in_array($key, $automationPages, true) ? 'nav-automation' : 'nav-gib');
                        $cls = trim(($isActive ? 'active ' : '') . $catClass);
                    ?>
                    <a href="?page=<?= htmlspecialchars($key) ?>" class="<?= htmlspecialchars($cls) ?>"><?= htmlspecialchars($label) ?></a>
                <?php endforeach; ?>
            </div>
        </details>
    </div>

    <div class="nav-right">
        <details class="nav-dropdown" <?= $settingsActive ? 'open' : '' ?>>
            <summary class="<?= $settingsActive ? 'active' : '' ?>">AYARLAR</summary>
            <div class="dropdown-menu">
                <?php foreach ($settingsItems as $key => $label): ?>
                    <?php
                        $isActive = $page === $key;
                        $catClass = in_array($key, $trendyolPages, true) ? 'nav-trendyol'
                          : (in_array($key, $automationPages, true) ? 'nav-automation' : 'nav-gib');
                        $cls = trim(($isActive ? 'active ' : '') . $catClass);
                    ?>
                    <a href="?page=<?= htmlspecialchars($key) ?>" class="<?= htmlspecialchars($cls) ?>"><?= htmlspecialchars($label) ?></a>
                <?php endforeach; ?>
            </div>
        </details>

        <?php if (function_exists('authIsAuthenticated') && authIsAuthenticated()): ?>
        <span class="user-chip">
            <span style="font-size:14px;">👤</span> <?= htmlspecialchars(authCurrentUsername() ?? '') ?>
        </span>
        <form method="POST" action="index.php" style="display:inline;margin:0;"
              onsubmit="return confirm('Çıkış yapmak istediğine emin misin?');">
            <input type="hidden" name="action" value="do_logout">
            <?= csrfField() ?>
            <button type="submit" class="logout-btn" style="border:none;cursor:pointer;">Çıkış</button>
        </form>
        <?php endif; ?>
    </div>
</div>
