<?php
$pageMap = [
    'create_invoice' => 'create_invoice.php',
    'list_documents' => 'list_documents.php',
    'document_detail' => 'document_detail.php',
    'document_html' => 'document_html.php',
    'document_download' => 'document_download.php',
    'delete_document' => 'delete_document.php',
    'sms_sign' => 'sms_sign.php',
    'gib_settings' => 'gib_settings.php',
    'trendyol_orders' => 'trendyol_orders.php',
    'trendyol_settings' => 'trendyol_settings.php',
    'trendyol_invoice_files' => 'trendyol_invoice_files.php',
    'automation_settings' => 'automation_settings.php',
    'automation_dashboard' => 'automation_dashboard.php',
    'automation_maintenance' => 'automation_maintenance.php',
    'login' => 'login.php',
    'setup_admin' => 'setup_admin.php',
];
$pageFile = $pageMap[$page] ?? $pageMap['automation_dashboard'];

require __DIR__ . '/partials/header.php';
// Nav: sadece login olunmussa goster (login/setup_admin sayfalari icin gizli)
if (function_exists('authIsAuthenticated') && authIsAuthenticated()) {
    require __DIR__ . '/partials/nav.php';
}
echo '<div class="content">';
require __DIR__ . '/partials/messages.php';
require __DIR__ . '/../pages/' . $pageFile;
echo '</div>';
require __DIR__ . '/partials/footer.php';
