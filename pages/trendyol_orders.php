<?php
    $formatMoney = static function ($value): string {
        if ($value === null || $value === '') {
            return '-';
        }
        return number_format((float) $value, 2, ',', '.') . ' ₺';
    };

    // Group orders by package id, but keep lines visible under package
    $packageGroups = [];
    if (!empty($trendyolOrders)) {
        foreach ($trendyolOrders as $order) {
            $packageId = (string) ($order['shipmentPackageId'] ?? '-');
            $orderNumber = (string) ($order['orderNumber'] ?? '-');
            $customerName = trim(($order['customerFirstName'] ?? '') . ' ' . ($order['customerLastName'] ?? ''));
            $status = (string) ($order['shipmentPackageStatus'] ?? $order['status'] ?? '-');
            [$tarih, $saat] = trendyolDateParts((int) ($order['orderDate'] ?? 0));
            [$mtarih, $msaat] = trendyolUnixDateParts((int) ($order['lastModifiedDate'] ?? 0));
            $cargoProvider = (string) ($order['cargoProviderName'] ?? '-');
            $cargoTracking = (string) ($order['cargoTrackingNumber'] ?? '-');
            $shipmentAddress = $order['shipmentAddress'] ?? [];
            $addrCity = (string) ($shipmentAddress['city'] ?? '');
            $addrDistrict = (string) ($shipmentAddress['district'] ?? '');
            $addrFull = (string) ($shipmentAddress['fullAddress'] ?? $shipmentAddress['address1'] ?? '');

            $invoiceAddress = $order['invoiceAddress'] ?? [];
            $taxNumber = automationTrendyolRecipientIdentity(is_array($order) ? $order : []);
            $taxOffice = (string) ($invoiceAddress['taxOffice'] ?? '');

            // Yurtdışı sipariş tespiti: fatura/teslim ülkesi TR değilse veya para birimi TRY değilse
            $invCountry = strtoupper((string) ($invoiceAddress['countryCode'] ?? 'TR'));
            $shipCountry = strtoupper((string) ($shipmentAddress['countryCode'] ?? 'TR'));
            $currencyCode = strtoupper((string) ($order['currencyCode'] ?? 'TRY'));
            $isForeign = ($invCountry !== 'TR' || $shipCountry !== 'TR' || $currencyCode !== 'TRY');

            if (!isset($packageGroups[$packageId])) {
                $packageGroups[$packageId] = [
                    'packageId' => $packageId,
                    'orderNumber' => $orderNumber,
                    'customerName' => $customerName,
                    'taxNumber' => $taxNumber,
                    'taxOffice' => $taxOffice,
                    'status' => $status,
                    'orderDate' => $tarih,
                    'orderTime' => $saat,
                    'modifiedDate' => $mtarih,
                    'modifiedTime' => $msaat,
                    'city' => $addrCity,
                    'district' => $addrDistrict,
                    'address' => $addrFull,
                    'cargo' => $cargoProvider,
                    'cargoTracking' => $cargoTracking,
                    'invCountry' => $invCountry,
                    'shipCountry' => $shipCountry,
                    'currencyCode' => $currencyCode,
                    'isForeign' => $isForeign,
                    'lines' => [],
                ];
            }

            foreach (($order['lines'] ?? []) as $line) {
                $qty = (float) ($line['quantity'] ?? 1);
                $unit = (float) ($line['lineUnitPrice'] ?? $line['price'] ?? 0);
                $packageGroups[$packageId]['lines'][] = [
                    'lineId' => (string) ($line['lineId'] ?? $line['id'] ?? '-'),
                    'productName' => (string) ($line['productName'] ?? '-'),
                    'sku' => (string) ($line['merchantSku'] ?? '-'),
                    'barcode' => (string) ($line['barcode'] ?? '-'),
                    'quantity' => $qty,
                    'unitPrice' => $unit,
                    'lineTotal' => $qty * $unit,
                    'vatRate' => (float) ($line['vatRate'] ?? 0),
                ];
            }
        }
    }

    // Flattened lines count for summary + line-level filters
    $flattenedLines = [];
    foreach ($packageGroups as $g) {
        foreach (($g['lines'] ?? []) as $ln) {
            $flattenedLines[] = [
                'packageId' => $g['packageId'],
                'orderNumber' => $g['orderNumber'],
                'customerName' => $g['customerName'],
                'taxNumber' => $g['taxNumber'],
                'taxOffice' => $g['taxOffice'],
                'status' => $g['status'],
                'orderDate' => $g['orderDate'],
                'orderTime' => $g['orderTime'],
                'modifiedDate' => $g['modifiedDate'],
                'modifiedTime' => $g['modifiedTime'],
                'city' => $g['city'],
                'district' => $g['district'],
                'address' => $g['address'],
                'cargo' => $g['cargo'],
                'cargoTracking' => $g['cargoTracking'],
                'productName' => $ln['productName'] ?? '',
                'sku' => $ln['sku'] ?? '',
                'barcode' => $ln['barcode'] ?? '',
                'lineTotal' => $ln['lineTotal'] ?? 0,
            ];
        }
    }

    // Get unique values for filter dropdowns
    $uniqueStatuses = array_unique(array_column($flattenedLines, 'status'));
    $uniqueCities = array_unique(array_filter(array_column($flattenedLines, 'city')));
    $uniqueCargos = array_unique(array_filter(array_column($flattenedLines, 'cargo')));
    // Order date (dd/mm/yyyy) parts for year/month/day filters
    $uniqueOrderYears = [];
    foreach ($flattenedLines as $l) {
        $od = (string) ($l['orderDate'] ?? '');
        if (preg_match('/^(\d{2})\/(\d{2})\/(\d{4})$/', $od, $m)) {
            $uniqueOrderYears[(int) $m[3]] = true;
        }
    }
    $uniqueOrderYears = array_keys($uniqueOrderYears);
    sort($uniqueOrderYears);
    sort($uniqueStatuses);
    sort($uniqueCities);
    sort($uniqueCargos);

    // Local "invoice uploaded to Trendyol" marker (persists even if order cache is cleared)
    $uplErr = null;
    $uploadedInvoiceSet = loadTrendyolInvoiceUploadSet($dbConfig, $uplErr);
    $uncertainClaimError = null;
    $uncertainTrendyolClaims = listGibTrendyolUncertainClaims($dbConfig, 50, $uncertainClaimError);
?>
<style>
    .filter-section {
        background: var(--surface-2);
        border: 1px solid var(--border);
        border-radius: 8px;
        padding: 15px;
        margin-bottom: 20px;
    }
    .filter-section h4 {
        margin: 0 0 15px 0;
        color: var(--text);
        font-size: 14px;
        font-weight: 600;
        display: flex;
        align-items: center;
        gap: 8px;
    }
    .filter-grid {
        display: grid;
        grid-template-columns: repeat(auto-fill, minmax(180px, 1fr));
        gap: 12px;
    }
    .filter-group {
        display: flex;
        flex-direction: column;
        gap: 4px;
    }
    .filter-group label {
        font-size: 11px;
        font-weight: 600;
        color: var(--muted);
        text-transform: uppercase;
    }
    .filter-group input,
    .filter-group select {
        padding: 6px 10px;
        border: 1px solid var(--border);
        border-radius: 4px;
        font-size: 13px;
        transition: border-color 0.2s;
        background: var(--surface);
        color: var(--text);
    }
    .filter-group input:focus,
    .filter-group select:focus {
        border-color: var(--brand-500);
        outline: none;
        box-shadow: var(--focus);
    }
    .filter-actions {
        display: flex;
        gap: 10px;
        margin-top: 15px;
        padding-top: 15px;
        border-top: 1px solid var(--border);
    }
    .btn-filter {
        padding: 8px 16px;
        border: none;
        border-radius: 4px;
        font-size: 13px;
        font-weight: 500;
        cursor: pointer;
        transition: all 0.2s;
    }
    .btn-filter-apply {
        background: var(--brand-600);
        color: white;
    }
    .btn-filter-apply:hover {
        background: var(--brand-700);
    }
    .btn-filter-clear {
        background: var(--brand-100);
        color: var(--text);
    }
    .btn-filter-clear:hover {
        background: #d1d5db;
    }
    
    .data-table-wrapper {
        overflow-x: auto;
        border: 1px solid var(--border);
        border-radius: 8px;
        margin-top: 20px;
    }
    .data-table {
        width: 100%;
        border-collapse: collapse;
        font-size: 13px;
        white-space: nowrap;
    }
    .data-table thead {
        background: linear-gradient(135deg, var(--brand-700) 0%, var(--brand-600) 100%);
        color: white;
        position: sticky;
        top: 0;
        z-index: 10;
    }
    .data-table thead th {
        padding: 12px 10px;
        text-align: left;
        font-weight: 600;
        font-size: 12px;
        text-transform: uppercase;
        letter-spacing: 0.5px;
        cursor: pointer;
        user-select: none;
        position: relative;
    }
    .data-table thead th:hover {
        background: rgba(255,255,255,0.1);
    }
    .data-table thead th.sort-asc::after {
        content: ' ▲';
        font-size: 10px;
    }
    .data-table thead th.sort-desc::after {
        content: ' ▼';
        font-size: 10px;
    }
    .data-table tbody tr {
        border-bottom: 1px solid var(--brand-100);
        transition: background 0.15s;
    }
    .data-table tbody tr:hover {
        background: var(--surface-2);
    }
    .data-table tbody tr.selected {
        background: var(--brand-100);
    }
    .data-table tbody td {
        padding: 10px;
        vertical-align: middle;
    }
    .data-table tbody td.numeric {
        text-align: right;
        font-family: 'Roboto Mono', monospace;
    }
    
    .status-badge {
        display: inline-block;
        padding: 4px 8px;
        border-radius: 12px;
        font-size: 11px;
        font-weight: 600;
        text-transform: uppercase;
    }
    /* More professional, muted status colors */
    .status-Created { background: var(--warning-bg); color: var(--warning-fg); }
    .status-Awaiting { background: var(--warning-bg); color: var(--warning-fg); }
    .status-UnDelivered { background: var(--warning-bg); color: var(--warning-fg); }
    .status-Picking { background: #eef2f7; color: var(--text); }
    .status-Shipped { background: #eef2f7; color: var(--text); }
    .status-Invoiced { background: var(--success-bg); color: var(--success-fg); }
    .status-Delivered { background: var(--success-bg); color: var(--success-fg); }
    .status-Cancelled { background: var(--danger-bg); color: var(--danger-fg); }
    .status-Returned { background: var(--danger-bg); color: var(--danger-fg); }
    
    .summary-bar {
        display: flex;
        gap: 20px;
        padding: 15px;
        background: linear-gradient(135deg, var(--surface-2) 0%, #eef0f3 100%);
        border-radius: 8px;
        margin-bottom: 20px;
        flex-wrap: wrap;
    }
    .summary-item {
        display: flex;
        flex-direction: column;
        gap: 2px;
    }
    .summary-label {
        font-size: 11px;
        color: var(--muted);
        text-transform: uppercase;
        font-weight: 600;
    }
    .summary-value {
        font-size: 18px;
        font-weight: 700;
        color: var(--text);
    }
    .summary-value.highlight {
        color: var(--brand-600);
    }
    
    .bulk-actions {
        display: flex;
        gap: 10px;
        padding: 15px;
        background: var(--surface-2);
        border-radius: 8px;
        margin-top: 20px;
        align-items: center;
        flex-wrap: wrap;
        border: 1px solid var(--border);
    }
    .bulk-actions .selected-count {
        font-size: 14px;
        color: var(--text);
        margin-right: auto;
    }
    
    .product-cell {
        max-width: 250px;
        white-space: normal;
        line-height: 1.4;
    }
    .sku-badge {
        display: inline-block;
        background: var(--brand-100);
        padding: 2px 6px;
        border-radius: 3px;
        font-size: 11px;
        font-family: 'Roboto Mono', monospace;
        color: var(--text);
    }
    
    .no-data {
        text-align: center;
        padding: 60px 20px;
        color: #6c757d;
    }
    .no-data-icon {
        font-size: 48px;
        margin-bottom: 15px;
        opacity: 0.5;
    }
    
    .export-buttons {
        display: flex;
        gap: 8px;
    }
    .btn-export {
        padding: 6px 12px;
        border: 1px solid #ced4da;
        background: white;
        border-radius: 4px;
        font-size: 12px;
        cursor: pointer;
        transition: all 0.2s;
    }
    .btn-export:hover {
        background: var(--surface-2);
        border-color: var(--brand-700);
        color: var(--brand-700);
    }

    /* Fatura tarihi modal */
    .invoice-date-modal {
        position: fixed;
        inset: 0;
        z-index: 9999;
        display: flex;
        align-items: center;
        justify-content: center;
        padding: 20px;
    }
    .invoice-date-modal-backdrop {
        position: absolute;
        inset: 0;
        background: rgba(0,0,0,0.5);
    }
    .invoice-date-modal-box {
        position: relative;
        background: var(--surface, #fff);
        border-radius: 12px;
        box-shadow: 0 20px 60px rgba(0,0,0,0.2);
        padding: 24px;
        max-width: 420px;
        width: 100%;
        border: 1px solid var(--border, #e5e7eb);
    }
    .invoice-date-modal-title {
        margin: 0 0 8px 0;
        font-size: 18px;
        color: var(--text, #111);
    }
    .invoice-date-modal-desc {
        margin: 0 0 20px 0;
        font-size: 13px;
        color: var(--muted, #6b7280);
        line-height: 1.4;
    }
    .invoice-date-options {
        display: flex;
        flex-direction: column;
        gap: 12px;
        margin-bottom: 16px;
    }
    .invoice-date-option {
        display: flex;
        align-items: center;
        gap: 10px;
        cursor: pointer;
        font-size: 14px;
        color: var(--text, #111);
    }
    .invoice-date-option input { cursor: pointer; }
    .invoice-date-custom-fields {
        display: flex;
        flex-direction: column;
        gap: 8px;
        margin-bottom: 20px;
        padding: 12px;
        background: var(--surface-2, #f9fafb);
        border-radius: 8px;
    }
    .invoice-date-label {
        font-size: 12px;
        font-weight: 600;
        color: var(--muted, #6b7280);
    }
    .invoice-date-input {
        padding: 8px 12px;
        border: 1px solid var(--border, #e5e7eb);
        border-radius: 6px;
        font-size: 14px;
    }
    .invoice-date-modal-actions {
        display: flex;
        justify-content: flex-end;
        gap: 10px;
    }
</style>

<h2 style="margin-bottom: 20px; color: #333;">Trendyol Sipariş Paketleri</h2>
<?php
    $manualNext = $_SESSION['manual_draft_next'] ?? null;
    if (is_array($manualNext) && !empty($manualNext['uuids'])):
        $nextUuids = array_values(array_filter(array_map('strval', $manualNext['uuids'])));
?>
<div class="filter-section" style="border-color:#a7f3d0;background:#ecfdf5;margin-bottom:20px;">
    <h4 style="margin:0 0 8px;">Sıradaki adım — taslaklar hazır</h4>
    <p style="margin:0 0 10px;font-size:13px;color:#047857;">
        <?= count($nextUuids) ?> UUID kuyruğa yazıldı. SMS ile imzalayın; sonra Belge İndir’den imzalı PDF alıp Trendyol’a yükleyebilirsiniz (otomasyon bu adımları kendisi yapar).
    </p>
    <p style="font-family:monospace;font-size:12px;word-break:break-all;"><?= htmlspecialchars(implode(', ', $nextUuids)) ?></p>
    <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:10px;">
        <a class="btn btn-primary" href="?page=sms_sign&amp;add_uuid=<?= rawurlencode((string) $nextUuids[0]) ?>">SMS Onay sayfasına git</a>
        <a class="btn" href="?page=document_download">İmzalı PDF indir</a>
        <a class="btn" href="?page=trendyol_invoice_files">Trendyol’a yükle</a>
    </div>
</div>
<?php
        unset($_SESSION['manual_draft_next']);
    endif;
?>
<p style="margin-bottom: 15px; color: #555;">
    Trendyol API üzerinden sipariş paketleri çekilir. Her ürün satırı ayrı ayrı listelenir ve fatura kesilebilir.
</p>

<!-- API Query Form (action = aynı sayfa; POST sonrası page=trendyol_orders kalsın diye) -->
<form method="POST" action="?page=trendyol_orders" style="margin-bottom: 20px;" id="trendyol-fetch-form">
        <?= csrfField() ?>
    <input type="hidden" name="action" id="tr_action" value="trendyol_fetch">
    <input type="hidden" name="page" value="trendyol_orders">
    <div class="filter-section">
        <h4>🔍 API Sorgu Parametreleri</h4>
        <div style="margin-bottom:12px;">
            <button class="btn btn-secondary" type="button" id="trPresetDelivered14">
                Son 14 gün / Delivered / faturasız
            </button>
        </div>
        <div class="filter-grid">
            <div class="filter-group">
                <label>Statü</label>
                <select name="tr_status[]" id="tr_status" multiple style="height: 80px;">
                    <option value="">Tümü</option>
                    <option value="Awaiting">Awaiting</option>
                    <option value="Created">Created</option>
                    <option value="Picking">Picking</option>
                    <option value="Invoiced">Invoiced</option>
                    <option value="Shipped">Shipped</option>
                    <option value="Cancelled">Cancelled</option>
                    <option value="Delivered">Delivered</option>
                    <option value="UnDelivered">UnDelivered</option>
                    <option value="Returned">Returned</option>
                    <option value="AtCollectionPoint">AtCollectionPoint</option>
                    <option value="UnPacked">UnPacked</option>
                    <option value="UnSupplied">UnSupplied</option>
                </select>
            </div>
            <div class="filter-group">
                <label>Başlangıç Tarihi</label>
                <input type="date" name="tr_start_date" id="tr_start_date"
                       max="<?= htmlspecialchars((new DateTimeImmutable('today', new DateTimeZone('Europe/Istanbul')))->format('Y-m-d')) ?>">
            </div>
            <div class="filter-group">
                <label>Bitiş Tarihi</label>
                <input type="date" name="tr_end_date" id="tr_end_date"
                       max="<?= htmlspecialchars((new DateTimeImmutable('today', new DateTimeZone('Europe/Istanbul')))->format('Y-m-d')) ?>">
            </div>
            <div class="filter-group">
                <label>Tarih Alanı</label>
                <select name="tr_date_field" id="tr_date_field">
                    <option value="lastModifiedDate">Paket Güncelleme (Cursor Stream)</option>
                    <option value="orderDate" selected>Sipariş Tarihi (Klasik)</option>
                </select>
            </div>
        </div>
        <details style="margin-top:12px;">
            <summary style="cursor:pointer;font-weight:600;">Gelişmiş alanlar</summary>
            <div class="filter-grid" style="margin-top:12px;">
            <div class="filter-group">
                <label>Sıralama Alanı</label>
                <select name="tr_order_field">
                    <option value="PackageLastModifiedDate">PackageLastModifiedDate</option>
                </select>
            </div>
            <div class="filter-group">
                <label>Sıralama Yönü</label>
                <select name="tr_order_dir">
                    <option value="DESC">Yeni → Eski</option>
                    <option value="ASC">Eski → Yeni</option>
                </select>
            </div>
            <div class="filter-group">
                <label>Sipariş No</label>
                <input type="text" name="tr_order_number" placeholder="10654411111">
            </div>
            <div class="filter-group">
                <label>Paket ID</label>
                <input type="text" name="tr_package_ids" placeholder="33301111111">
            </div>
            <div class="filter-group">
                <label>Sayfa</label>
                <input type="number" name="tr_page" value="0" min="0" max="49">
            </div>
            <div class="filter-group">
                <label>Liste Adedi</label>
                <input type="number" name="tr_size" value="50" min="1" max="200">
            </div>
            <div class="filter-group">
                <label>Cache Limiti</label>
                <input type="number" name="tr_cache_limit" value="1000" min="1" max="5000">
            </div>
            </div>
        </details>
        <div style="display: flex; gap: 20px; margin-top: 15px;">
            <label style="display:flex;gap:8px;align-items:center;cursor:pointer;">
                <input type="checkbox" name="tr_fetch_all" value="1"> Tüm sayfaları çek
            </label>
            <label style="display:flex;gap:8px;align-items:center;cursor:pointer;">
                <input type="checkbox" name="tr_split_daily" value="1"> Tarih aralığını gün gün daralt (10.000 kayıt penceresi için)
            </label>
            <label style="display:flex;gap:8px;align-items:center;cursor:pointer;">
                <input type="checkbox" name="tr_auto_clear_cache" value="1"> Çekmeden önce veritabanı cache temizle
            </label>
            <label style="display:flex;gap:8px;align-items:center;cursor:pointer;">
                <input type="checkbox" name="tr_only_uninvoiced" id="tr_only_uninvoiced" value="1"> Faturası kesilmemişler
            </label>
        </div>
        <p style="margin-top:10px;font-size:12px;color:#6b7280;">
            <strong>İpucu:</strong> Tarihleri birlikte seçin; tek sorgu en fazla 14 gün olabilir. Sipariş Tarihi klasik serviste son bir ayı, Paket Güncelleme cursor stream ile son üç ayı destekler (tarih yoksa son iki hafta). Klasik servis 10.000 kayıtlık pencereye ulaşırsa aralığı daraltmanız istenir.
        </p>
        <div class="filter-actions">
            <button class="btn btn-primary" type="submit" onclick="document.getElementById('tr_action').value='trendyol_fetch'">
                📥 API'den Getir
            </button>
            <button class="btn btn-secondary" type="submit" onclick="document.getElementById('tr_action').value='trendyol_load_cache'">
                💾 Cache'den Getir
            </button>
            <button class="btn btn-secondary" type="submit"
                    onclick="if(!confirm('Trendyol cache (paketler + satırlar) temizlenecek. Devam edilsin mi?')) return false; document.getElementById('tr_action').value='trendyol_clear_cache';">
                🧹 Cache Temizle
            </button>
        </div>
    </div>
</form>

<!-- Quick cleanup actions (DB-only) -->
<form method="POST" action="" style="margin:-10px 0 20px 0;">
        <?= csrfField() ?>
    <input type="hidden" name="action" value="gib_clear_downloaded_trendyol_queue">
    <input type="hidden" name="page" value="trendyol_orders">
    <button class="btn btn-secondary" type="submit"
            onclick="return confirm('İndirilen PDF kuyruk kayıtları görünümden arşivlenecek. Paket/UUID koruması ve PDF dosyaları korunur. Devam edilsin mi?');">
        🗄️ İndirilen PDF Kuyruğunu Arşivle
    </button>
    <small style="margin-left:10px;color:#6b7280;">
        (İdempotency kanıtını silmez)
    </small>
</form>

<details class="filter-section" style="margin-bottom:20px;" <?= !empty($uncertainTrendyolClaims) ? 'open' : '' ?>>
    <summary style="cursor:pointer;font-weight:700;color:var(--text);">
        Belirsiz GIB taslagini pakete bagla
        <?php if (!empty($uncertainTrendyolClaims)): ?>
            (<?= count($uncertainTrendyolClaims) ?> bekleyen)
        <?php endif; ?>
    </summary>
    <p style="margin:12px 0;color:var(--muted);font-size:13px;">
        Yalnız GİB portalında zaten bulunan taslağı kullanır. Yeni fatura oluşturmaz.
        UUID boşsa Dashboard’daki gibi tarih/VKN/tutar/sipariş no ile tekil taslak aranır.
        Birden fazla aday veya cache yoksa UUID girin.
    </p>
    <?php if ($uncertainClaimError !== null): ?>
        <p style="color:#b91c1c;">Belirsiz claim listesi okunamadi.</p>
    <?php elseif (empty($uncertainTrendyolClaims)): ?>
        <p style="color:var(--muted);">UUID bekleyen belirsiz paket kaydi yok.</p>
    <?php else: ?>
        <form method="POST" action="?page=trendyol_orders">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="trendyol_reconcile_draft">
            <input type="hidden" name="page" value="trendyol_orders">
            <div class="filter-grid" style="margin-top:12px;">
                <div class="filter-group">
                    <label>Paket ID</label>
                    <select name="reconcile_package_id" required>
                        <option value="">Seciniz</option>
                        <?php foreach ($uncertainTrendyolClaims as $claim): ?>
                            <?php $claimPackageId = (string) ($claim['shipment_package_id'] ?? ''); ?>
                            <option value="<?= htmlspecialchars($claimPackageId, ENT_QUOTES, 'UTF-8') ?>">
                                <?= htmlspecialchars($claimPackageId, ENT_QUOTES, 'UTF-8') ?>
                                <?php
                                    $claimOrder = (string) (($claim['trendyol_order_number'] ?? '') ?: ($claim['cache_order_number'] ?? ''));
                                    $claimAmt = $claim['total_amount'] ?? $claim['package_total_price'] ?? null;
                                    $claimErr = (string) (($claim['last_error'] ?? '') ?: ($claim['automation_error'] ?? ''));
                                ?>
                                <?php if ($claimOrder !== ''): ?> — <?= htmlspecialchars($claimOrder, ENT_QUOTES, 'UTF-8') ?><?php endif; ?>
                                <?php if (is_numeric($claimAmt)): ?> — <?= htmlspecialchars(number_format((float) $claimAmt, 2, ',', '.')) ?> TL<?php endif; ?>
                                <?php if ($claimErr !== ''): ?> — <?= htmlspecialchars(mb_strimwidth($claimErr, 0, 40, '…'), ENT_QUOTES, 'UTF-8') ?><?php endif; ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="filter-group">
                    <label>GIB ETTN / UUID (isteğe bağlı)</label>
                    <input type="text" name="reconcile_uuid" maxlength="36"
                           pattern="[0-9a-fA-F-]{36}" placeholder="Boş bırak: GİB'de otomatik bul">
                </div>
                <div class="filter-group">
                    <label>GIB Fatura Tarihi (isteğe bağlı)</label>
                    <input type="date" name="reconcile_invoice_date"
                           max="<?= htmlspecialchars((new DateTimeImmutable('today', new DateTimeZone('Europe/Istanbul')))->format('Y-m-d')) ?>">
                </div>
            </div>
            <label style="display:flex;gap:8px;align-items:flex-start;margin-top:14px;cursor:pointer;">
                <input type="checkbox" name="reconcile_confirm" value="1" required>
                <span>GIB taslagini tarih, tutar, alici ve siparis numarasiyla kontrol ettim; yeni fatura kesilmeden bu pakete baglanmasini onayliyorum.</span>
            </label>
            <button class="btn btn-secondary" type="submit" style="margin-top:12px;"
                    onclick="return confirm('Bu islem yeni fatura kesmez. Girilen GIB taslagi paketle eslestirilecek. Devam edilsin mi?');">
                Taslagi dogrula ve bagla
            </button>
        </form>
    <?php endif; ?>
</details>

<?php if (!empty($flattenedLines)): ?>
    <!-- Summary Bar -->
    <div class="summary-bar">
        <div class="summary-item">
            <span class="summary-label">Toplam Paket</span>
            <span class="summary-value highlight" id="totalPackages"><?= count($packageGroups) ?></span>
        </div>
        <div class="summary-item">
            <span class="summary-label">Toplam Ürün Satırı</span>
            <span class="summary-value highlight" id="totalLines"><?= count($flattenedLines) ?></span>
        </div>
        <div class="summary-item">
            <span class="summary-label">Görünen Paket</span>
            <span class="summary-value" id="visiblePackages"><?= count($packageGroups) ?></span>
        </div>
        <div class="summary-item">
            <span class="summary-label">Seçili</span>
            <span class="summary-value" id="selectedRows">0</span>
        </div>
        <div class="summary-item">
            <span class="summary-label">Toplam Tutar</span>
            <span class="summary-value" id="totalAmount"><?= $formatMoney(array_sum(array_column($flattenedLines, 'lineTotal'))) ?></span>
        </div>
        <div class="export-buttons" style="margin-left: auto;">
            <button class="btn-export" onclick="exportTable('csv')">📄 CSV</button>
            <button class="btn-export" onclick="exportTable('excel')">📊 Excel</button>
            <button class="btn-export" onclick="window.print()">🖨️ Yazdır</button>
        </div>
    </div>

    <!-- Table Filters -->
    <div class="filter-section" id="tableFilters">
        <h4>🎯 Tablo Filtreleri</h4>
        <div class="filter-grid">
            <div class="filter-group">
                <label>Paket ID</label>
                <input type="text" id="filter-packageId" placeholder="Ara...">
            </div>
            <div class="filter-group">
                <label>Sipariş No</label>
                <input type="text" id="filter-orderNumber" placeholder="Ara...">
            </div>
            <div class="filter-group">
                <label>Müşteri</label>
                <input type="text" id="filter-customer" placeholder="Ara...">
            </div>
            <div class="filter-group">
                <label>Statü</label>
                <select id="filter-status">
                    <option value="">Tümü</option>
                    <?php foreach ($uniqueStatuses as $st): ?>
                        <option value="<?= htmlspecialchars($st) ?>"><?= htmlspecialchars($st) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="filter-group">
                <label>Sipariş Yılı</label>
                <select id="filter-orderYear">
                    <option value="">Tümü</option>
                    <?php foreach ($uniqueOrderYears as $yy): ?>
                        <option value="<?= htmlspecialchars((string) $yy) ?>"><?= htmlspecialchars((string) $yy) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="filter-group">
                <label>Sipariş Ayı</label>
                <select id="filter-orderMonth">
                    <option value="">Tümü</option>
                    <?php for ($mm = 1; $mm <= 12; $mm++): ?>
                        <?php $mmStr = str_pad((string) $mm, 2, '0', STR_PAD_LEFT); ?>
                        <option value="<?= htmlspecialchars($mmStr) ?>"><?= htmlspecialchars($mmStr) ?></option>
                    <?php endfor; ?>
                </select>
            </div>
            <div class="filter-group">
                <label>Sipariş Günü</label>
                <select id="filter-orderDay">
                    <option value="">Tümü</option>
                    <?php for ($dd = 1; $dd <= 31; $dd++): ?>
                        <?php $ddStr = str_pad((string) $dd, 2, '0', STR_PAD_LEFT); ?>
                        <option value="<?= htmlspecialchars($ddStr) ?>"><?= htmlspecialchars($ddStr) ?></option>
                    <?php endfor; ?>
                </select>
            </div>
            <div class="filter-group">
                <label>Şehir</label>
                <select id="filter-city">
                    <option value="">Tümü</option>
                    <?php foreach ($uniqueCities as $city): ?>
                        <option value="<?= htmlspecialchars($city) ?>"><?= htmlspecialchars($city) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="filter-group">
                <label>Ürün Adı</label>
                <input type="text" id="filter-product" placeholder="Ara...">
            </div>
            <div class="filter-group">
                <label>SKU</label>
                <input type="text" id="filter-sku" placeholder="Ara...">
            </div>
            <div class="filter-group">
                <label>Barkod</label>
                <input type="text" id="filter-barcode" placeholder="Ara...">
            </div>
            <div class="filter-group">
                <label>Kargo</label>
                <select id="filter-cargo">
                    <option value="">Tümü</option>
                    <?php foreach ($uniqueCargos as $cargo): ?>
                        <option value="<?= htmlspecialchars($cargo) ?>"><?= htmlspecialchars($cargo) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="filter-group">
                <label>Min Tutar (₺)</label>
                <input type="number" id="filter-minAmount" placeholder="0" step="0.01">
            </div>
            <div class="filter-group">
                <label>Max Tutar (₺)</label>
                <input type="number" id="filter-maxAmount" placeholder="99999" step="0.01">
            </div>
        </div>
        <div class="filter-actions">
            <button class="btn-filter btn-filter-apply" type="button" onclick="applyFilters()">Filtrele</button>
            <button class="btn-filter btn-filter-clear" type="button" onclick="clearFilters()">Temizle</button>
        </div>
    </div>

    <!-- Data Table -->
    <form method="POST" action="" id="invoice-form">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="trendyol_invoice">
        <input type="hidden" name="page" value="trendyol_orders">
        <input type="hidden" name="tr_invoice_mode" id="tr_invoice_mode" value="selected">
        <input type="hidden" name="tr_invoice_date_mode" id="tr_invoice_date_mode" value="original">
        <input type="hidden" name="tr_invoice_custom_date" id="tr_invoice_custom_date" value="">
        <input type="hidden" name="tr_invoice_custom_time" id="tr_invoice_custom_time" value="">
        <div id="selectedPackageInputs"></div>
        
        <div class="data-table-wrapper" style="max-height: 600px; overflow-y: auto;">
            <table class="data-table" id="ordersTable">
                <thead>
                    <tr>
                        <th style="width: 40px;">
                            <input type="checkbox" id="selectAll" title="Tümünü seç">
                        </th>
                        <th data-sort="packageId">Paket ID</th>
                        <th data-sort="orderNumber">Sipariş No</th>
                        <th data-sort="customerName">Müşteri</th>
                        <th data-sort="status">Statü</th>
                        <th data-sort="orderDate">Sipariş Tarihi</th>
                        <th data-sort="city">Şehir</th>
                        <th>Ürünler</th>
                        <th>SKU</th>
                        <th>Adet</th>
                        <th>Birim Fiyat</th>
                        <th>Satır Toplam</th>
                        <th>KDV %</th>
                        <th data-sort="cargo">Kargo</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($packageGroups as $pkg): ?>
                        <?php
                            $orderDay = '';
                            $orderMonth = '';
                            $orderYear = '';
                            $od = (string) ($pkg['orderDate'] ?? '');
                            if (preg_match('/^(\d{2})\/(\d{2})\/(\d{4})$/', $od, $m)) {
                                $orderDay = $m[1];
                                $orderMonth = $m[2];
                                $orderYear = $m[3];
                            }
                            $lineCount = count($pkg['lines'] ?? []);
                            $qtySum = 0.0;
                            $totalSum = 0.0;
                            $productSummary = [];
                            foreach (($pkg['lines'] ?? []) as $ln) {
                                $qtySum += (float) ($ln['quantity'] ?? 0);
                                $totalSum += (float) ($ln['lineTotal'] ?? 0);
                                $productSummary[] = (string) ($ln['productName'] ?? '') . ' ' . (string) ($ln['sku'] ?? '') . ' ' . (string) ($ln['barcode'] ?? '');
                            }
                            $filterText = strtolower(
                                $pkg['packageId'] . ' ' .
                                $pkg['orderNumber'] . ' ' .
                                $pkg['customerName'] . ' ' .
                                $pkg['status'] . ' ' .
                                $pkg['city'] . ' ' .
                                $pkg['district'] . ' ' .
                                $pkg['cargo'] . ' ' .
                                implode(' ', $productSummary)
                            );
                        ?>
                        <tr class="package-row"
                            data-package-id="<?= htmlspecialchars($pkg['packageId']) ?>"
                            data-order-number="<?= htmlspecialchars($pkg['orderNumber']) ?>"
                            data-customer="<?= htmlspecialchars(strtolower($pkg['customerName'])) ?>"
                            data-status="<?= htmlspecialchars($pkg['status']) ?>"
                            <?php
                                // API-side markers (invoiceLink / packageHistories:Invoiced) are checked from cached raw order below
                                // but at this stage we only have grouped package data. We still surface local marker in dataset.
                            ?>
                            data-local-invoiced="<?= isset($uploadedInvoiceSet[(string) $pkg['packageId']]) ? '1' : '0' ?>"
                            data-order-year="<?= htmlspecialchars($orderYear) ?>"
                            data-order-month="<?= htmlspecialchars($orderMonth) ?>"
                            data-order-day="<?= htmlspecialchars($orderDay) ?>"
                            data-city="<?= htmlspecialchars($pkg['city']) ?>"
                            data-product="<?= htmlspecialchars($filterText) ?>"
                            data-sku="<?= htmlspecialchars($filterText) ?>"
                            data-barcode="<?= htmlspecialchars($filterText) ?>"
                            data-cargo="<?= htmlspecialchars($pkg['cargo']) ?>"
                            data-amount="<?= (float) $totalSum ?>"
                            data-line-count="<?= (int) $lineCount ?>"
                        >
                            <td>
                                <?php
                                    $localInvoiced = isset($uploadedInvoiceSet[(string) $pkg['packageId']]);
                                    $isForeignPkg = !empty($pkg['isForeign']);
                                    $isAwaitingPkg = trendyolIsAwaitingStatus($pkg['status']);
                                    $cbDisabled = $localInvoiced || $isForeignPkg || $isAwaitingPkg;
                                    if ($localInvoiced) {
                                        $cbTitle = 'Bu paket için fatura dosyası Trendyol’a yüklenmiş (yeniden fatura kesilmez)';
                                    } elseif ($isForeignPkg) {
                                        $cbTitle = 'Yurtdışı sipariş — e-Arşiv kesilemez (ülke: '
                                            . htmlspecialchars($pkg['invCountry'] . '/' . $pkg['shipCountry'])
                                            . ', para birimi: ' . htmlspecialchars($pkg['currencyCode']) . ')';
                                    } elseif ($isAwaitingPkg) {
                                        $cbTitle = 'Awaiting paketi ödeme kontrolündedir; Trendyol bu statüde işlem yapılmamasını ister';
                                    } else {
                                        $cbTitle = 'Bu paketi seç (paketteki tüm ürünler faturaya gider)';
                                    }
                                ?>
                                <input type="checkbox"
                                       class="package-checkbox"
                                       data-package-id="<?= htmlspecialchars($pkg['packageId']) ?>"
                                       data-is-foreign="<?= $isForeignPkg ? '1' : '0' ?>"
                                       <?= $cbDisabled ? 'disabled' : '' ?>
                                       title="<?= htmlspecialchars($cbTitle) ?>">
                            </td>
                            <td><strong><?= htmlspecialchars($pkg['packageId']) ?></strong></td>
                            <td><?= htmlspecialchars($pkg['orderNumber']) ?></td>
                            <td>
                                <div><?= htmlspecialchars($pkg['customerName']) ?></div>
                                <?php if (!empty($pkg['taxNumber'])): ?>
                                    <small style="color: #6c757d;">VKN: <?= htmlspecialchars($pkg['taxNumber']) ?></small>
                                <?php endif; ?>
                            </td>
                            <td>
                                <span class="status-badge status-<?= htmlspecialchars($pkg['status']) ?>">
                                    <?= htmlspecialchars($pkg['status']) ?>
                                </span>
                                <?php if ($localInvoiced): ?>
                                    <span class="sku-badge" style="margin-left:6px;background:var(--success-bg);color:var(--success-fg);border:1px solid rgba(19,122,74,0.20);">
                                        Yüklendi
                                    </span>
                                <?php endif; ?>
                                <?php if ($isForeignPkg): ?>
                                    <span class="sku-badge"
                                          title="Fatura ülkesi: <?= htmlspecialchars($pkg['invCountry']) ?> · Teslim: <?= htmlspecialchars($pkg['shipCountry']) ?> · Para birimi: <?= htmlspecialchars($pkg['currencyCode']) ?>"
                                          style="margin-left:6px;background:var(--warning-bg, #fff7ed);color:var(--warning-fg, #9a3412);border:1px solid rgba(154,52,18,0.25);">
                                        🌍 Yurtdışı
                                    </span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?= htmlspecialchars($pkg['orderDate']) ?>
                                <br><small style="color: #6c757d;"><?= htmlspecialchars($pkg['orderTime']) ?></small>
                            </td>
                            <td>
                                <?= htmlspecialchars($pkg['city']) ?>
                                <?php if (!empty($pkg['district'])): ?>
                                    <br><small style="color: #6c757d;"><?= htmlspecialchars($pkg['district']) ?></small>
                                <?php endif; ?>
                            </td>
                            <td class="product-cell">
                                <button type="button" class="btn-export" onclick="togglePackageLines('<?= htmlspecialchars($pkg['packageId']) ?>')">
                                    <?= (int) $lineCount ?> ürün (göster/gizle)
                                </button>
                            </td>
                            <td><span class="sku-badge">—</span></td>
                            <td class="numeric"><?= number_format($qtySum, 0) ?></td>
                            <td class="numeric">—</td>
                            <td class="numeric" style="font-weight: 700;"><?= $formatMoney($totalSum) ?></td>
                            <td class="numeric">—</td>
                            <td>
                                <?= htmlspecialchars($pkg['cargo']) ?>
                                <?php if (!empty($pkg['cargoTracking']) && $pkg['cargoTracking'] !== '-'): ?>
                                    <br><small style="color: #6c757d;"><?= htmlspecialchars($pkg['cargoTracking']) ?></small>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php foreach (($pkg['lines'] ?? []) as $ln): ?>
                            <tr class="line-row"
                                data-parent-package-id="<?= htmlspecialchars($pkg['packageId']) ?>"
                                style="display:none;background:#fcfcff;"
                            >
                                <td></td>
                                <td colspan="6" style="color:#6c757d;">
                                    <span class="sku-badge">Ürün</span>
                                </td>
                                <td class="product-cell">
                                    <div><?= htmlspecialchars((string) ($ln['productName'] ?? '-')) ?></div>
                                    <?php if (!empty($ln['barcode']) && $ln['barcode'] !== '-'): ?>
                                        <small class="sku-badge"><?= htmlspecialchars((string) $ln['barcode']) ?></small>
                                    <?php endif; ?>
                                </td>
                                <td><span class="sku-badge"><?= htmlspecialchars((string) ($ln['sku'] ?? '-')) ?></span></td>
                                <td class="numeric"><?= number_format((float) ($ln['quantity'] ?? 0), 0) ?></td>
                                <td class="numeric"><?= $formatMoney((float) ($ln['unitPrice'] ?? 0)) ?></td>
                                <td class="numeric" style="font-weight: 600;"><?= $formatMoney((float) ($ln['lineTotal'] ?? 0)) ?></td>
                                <td class="numeric">%<?= number_format((float) ($ln['vatRate'] ?? 0), 0) ?></td>
                                <td></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <!-- Bulk Actions -->
        <div class="bulk-actions">
            <span class="selected-count">
                <strong id="selectedCount">0</strong> paket seçili
                <span style="color:#6c757d;">(satır: <strong id="selectedLineCount">0</strong>)</span>
            </span>
            <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;">
                        <div style="color:#6b7280;font-size:13px;line-height:1.4;">
                            Not: SMS/onay olmadan indirilen PDF “İMZASIZ” görünür.
                            PDF’leri <strong>Belge İndir</strong> sayfasındaki <strong>Trendyol PDF Kuyruğu</strong> bölümünden,
                            onay/imza sonrası toplu indirebilirsiniz.
                        </div>
            </div>
            <button class="btn btn-primary" type="button" onclick="openInvoiceDateModal('selected')">
                📄 Seçilen Paketlerden Fatura Oluştur
            </button>
            <button class="btn btn-secondary" type="button" onclick="openInvoiceDateModal('visible')">
                📋 Görünen Paketleri Faturalandır
            </button>
        </div>
    </form>

    <!-- Fatura tarihi seçim modalı -->
    <div id="invoiceDateModal" class="invoice-date-modal" style="display: none;" aria-hidden="true">
        <div class="invoice-date-modal-backdrop"></div>
        <div class="invoice-date-modal-box">
            <h3 class="invoice-date-modal-title">Fatura Tarihi</h3>
            <p class="invoice-date-modal-desc">Faturaların e-arşiv fatura <strong>tarihini</strong> seçin. Saatler sipariş tarihindeki saatlerle aynı kalır.</p>
            <div class="invoice-date-options">
                <label class="invoice-date-option">
                    <input type="radio" name="invoice_date_choice" value="original" checked>
                    <span>Mevcut sipariş tarihlerini kullan</span>
                </label>
                <label class="invoice-date-option">
                    <input type="radio" name="invoice_date_choice" value="custom">
                    <span>Belirli bir tarih kullan (saatler sipariş saatinde kalır)</span>
                </label>
            </div>
            <div id="invoiceDateCustomFields" class="invoice-date-custom-fields" style="display: none;">
                <label class="invoice-date-label">Tarih</label>
                <input type="date" id="invoiceCustomDate" class="invoice-date-input">
            </div>
            <div class="invoice-date-modal-actions">
                <button type="button" class="btn btn-secondary" onclick="closeInvoiceDateModal()">İptal</button>
                <button type="button" class="btn btn-primary" id="invoiceDateModalConfirm">Faturaları oluştur</button>
            </div>
        </div>
    </div>

    <!-- Store flattened data for JS operations -->
    <script>
        const flattenedData = <?= json_encode($flattenedLines, JSON_UNESCAPED_UNICODE) ?>;
    </script>

<?php else: ?>
    <div class="no-data">
        <div class="no-data-icon">📦</div>
        <h3>Henüz sipariş verisi yok</h3>
        <p>Yukarıdaki formu kullanarak Trendyol API'den sipariş paketlerini çekin.</p>
    </div>
<?php endif; ?>

<script>
// Filter functionality
function applyFilters() {
    const filters = {
        packageId: document.getElementById('filter-packageId').value.toLowerCase(),
        orderNumber: document.getElementById('filter-orderNumber').value.toLowerCase(),
        customer: document.getElementById('filter-customer').value.toLowerCase(),
        status: document.getElementById('filter-status').value,
        orderYear: document.getElementById('filter-orderYear').value,
        orderMonth: document.getElementById('filter-orderMonth').value,
        orderDay: document.getElementById('filter-orderDay').value,
        city: document.getElementById('filter-city').value,
        product: document.getElementById('filter-product').value.toLowerCase(),
        sku: document.getElementById('filter-sku').value.toLowerCase(),
        barcode: document.getElementById('filter-barcode').value.toLowerCase(),
        cargo: document.getElementById('filter-cargo').value,
        minAmount: parseFloat(document.getElementById('filter-minAmount').value) || 0,
        maxAmount: parseFloat(document.getElementById('filter-maxAmount').value) || Infinity
    };

    let visiblePackages = 0;
    let totalAmount = 0;

    document.querySelectorAll('#ordersTable tbody .package-row').forEach(pkgRow => {
        const data = {
            packageId: (pkgRow.dataset.packageId || '').toLowerCase(),
            orderNumber: (pkgRow.dataset.orderNumber || '').toLowerCase(),
            customer: (pkgRow.dataset.customer || ''),
            status: (pkgRow.dataset.status || ''),
            orderYear: pkgRow.dataset.orderYear || '',
            orderMonth: pkgRow.dataset.orderMonth || '',
            orderDay: pkgRow.dataset.orderDay || '',
            city: pkgRow.dataset.city || '',
            hay: (pkgRow.dataset.product || ''), // contains package + line searchable text
            cargo: pkgRow.dataset.cargo || '',
            amount: parseFloat(pkgRow.dataset.amount) || 0,
            packageIdRaw: pkgRow.dataset.packageId || ''
        };

        let visible = true;
        if (filters.packageId && !data.packageId.includes(filters.packageId)) visible = false;
        if (filters.orderNumber && !data.orderNumber.includes(filters.orderNumber)) visible = false;
        if (filters.customer && !data.customer.includes(filters.customer)) visible = false;
        if (filters.status && data.status !== filters.status) visible = false;
        if (filters.orderYear && data.orderYear !== filters.orderYear) visible = false;
        if (filters.orderMonth && data.orderMonth !== filters.orderMonth) visible = false;
        if (filters.orderDay && data.orderDay !== filters.orderDay) visible = false;
        if (filters.city && data.city !== filters.city) visible = false;
        if (filters.product && !data.hay.includes(filters.product)) visible = false;
        if (filters.sku && !data.hay.includes(filters.sku)) visible = false;
        if (filters.barcode && !data.hay.includes(filters.barcode)) visible = false;
        if (filters.cargo && data.cargo !== filters.cargo) visible = false;
        if (data.amount < filters.minAmount || data.amount > filters.maxAmount) visible = false;

        pkgRow.style.display = visible ? '' : 'none';

        // Hide all child line rows if package hidden; if shown, respect expanded state
        const expanded = pkgRow.classList.contains('expanded');
        document.querySelectorAll(`.line-row[data-parent-package-id="${CSS.escape(data.packageIdRaw)}"]`).forEach(lr => {
            if (!visible) {
                lr.style.display = 'none';
            } else {
                lr.style.display = expanded ? '' : 'none';
            }
        });

        if (visible) {
            visiblePackages++;
            totalAmount += data.amount;
        }
    });

    const vp = document.getElementById('visiblePackages');
    if (vp) vp.textContent = visiblePackages;
    document.getElementById('totalAmount').textContent = formatMoney(totalAmount);
    updateSelectedCount();
}

function clearFilters() {
    const scope = document.getElementById('tableFilters');
    if (!scope) return;
    scope.querySelectorAll('input[type="text"], input[type="number"]').forEach(el => el.value = '');
    scope.querySelectorAll('select').forEach(el => el.selectedIndex = 0);
    applyFilters();
}

// Format money
function formatMoney(amount) {
    return new Intl.NumberFormat('tr-TR', { 
        minimumFractionDigits: 2, 
        maximumFractionDigits: 2 
    }).format(amount) + ' ₺';
}

// Selection handling
function updateSelectedCount() {
    const checked = Array.from(document.querySelectorAll('.package-checkbox:checked'));
    const selectedPackages = new Set();
    checked.forEach(cb => selectedPackages.add(cb.dataset.packageId || ''));
    selectedPackages.delete('');

    // how many line rows are selected (by packages)
    let selectedLineRows = 0;
    selectedPackages.forEach(pid => {
        selectedLineRows += document.querySelectorAll(`.line-row[data-parent-package-id="${CSS.escape(pid)}"]`).length;
    });

    const pkgCount = selectedPackages.size;
    const sc = document.getElementById('selectedCount');
    if (sc) sc.textContent = pkgCount;
    const slc = document.getElementById('selectedLineCount');
    if (slc) slc.textContent = selectedLineRows;
    const sr = document.getElementById('selectedRows');
    if (sr) sr.textContent = pkgCount;

    syncSelectedPackageInputs(selectedPackages);
}

function setPackageChecked(packageId, checked) {
    document.querySelectorAll(`.package-checkbox[data-package-id="${CSS.escape(packageId)}"]`).forEach(cb => {
        cb.checked = checked;
    });
    const pkgRow = document.querySelector(`#ordersTable tbody .package-row[data-package-id="${CSS.escape(packageId)}"]`);
    if (pkgRow) pkgRow.classList.toggle('selected', checked);
    document.querySelectorAll(`.line-row[data-parent-package-id="${CSS.escape(packageId)}"]`).forEach(row => {
        row.classList.toggle('selected', checked);
    });
}

function syncSelectedPackageInputs(selectedPackagesSet) {
    const box = document.getElementById('selectedPackageInputs');
    if (!box) return;
    box.innerHTML = '';
    selectedPackagesSet.forEach(pid => {
        const input = document.createElement('input');
        input.type = 'hidden';
        input.name = 'tr_invoice_ids[]';
        input.value = pid;
        box.appendChild(input);
    });
}

function getVisiblePackageIds() {
    const set = new Set();
    document.querySelectorAll('#ordersTable tbody .package-row').forEach(row => {
        if (row.style.display !== 'none') {
            const pid = row.dataset.packageId;
            if (!pid) return;
            // Yurtdışı siparişleri toplu seçimde atla (e-Arşiv yalnızca yurtiçi)
            const foreignCb = row.querySelector('.package-checkbox[data-is-foreign="1"]');
            if (foreignCb) return;
            set.add(pid);
        }
    });
    return Array.from(set);
}

function getSelectedPackageIds() {
    const set = new Set();
    document.querySelectorAll('.package-checkbox:checked').forEach(cb => {
        const pid = cb.dataset.packageId;
        if (pid) set.add(pid);
    });
    return Array.from(set);
}

let invoiceSubmitMode = 'selected'; // 'selected' | 'visible'

function openInvoiceDateModal(mode) {
    invoiceSubmitMode = mode;
    const selected = getSelectedPackageIds();
    const visible = getVisiblePackageIds();
    const count = mode === 'selected' ? selected.length : visible.length;
    if (count === 0) {
        alert(mode === 'selected' ? 'Lütfen en az bir paket seçin.' : 'Görünen paket yok. Önce filtreyi genişletin.');
        return;
    }
    // Varsayılan belirli tarih: bugün
    const today = new Date();
    const y = today.getFullYear();
    const m = String(today.getMonth() + 1).padStart(2, '0');
    const d = String(today.getDate()).padStart(2, '0');
    const dateInput = document.getElementById('invoiceCustomDate');
    if (dateInput && !dateInput.value) dateInput.value = y + '-' + m + '-' + d;
    document.getElementById('invoiceDateModal').style.display = 'flex';
    document.getElementById('invoiceDateModal').setAttribute('aria-hidden', 'false');
}

function closeInvoiceDateModal() {
    document.getElementById('invoiceDateModal').style.display = 'none';
    document.getElementById('invoiceDateModal').setAttribute('aria-hidden', 'true');
}

function confirmInvoiceDateAndSubmit() {
    const choice = document.querySelector('input[name="invoice_date_choice"]:checked');
    const mode = choice ? choice.value : 'original';
    document.getElementById('tr_invoice_date_mode').value = mode;
    if (mode === 'custom') {
        const d = document.getElementById('invoiceCustomDate').value;
        if (!d) {
            alert('Belirli tarih seçeneği için lütfen bir tarih girin.');
            return;
        }
        document.getElementById('tr_invoice_custom_date').value = d;
        document.getElementById('tr_invoice_custom_time').value = '';
    } else {
        document.getElementById('tr_invoice_custom_date').value = '';
        document.getElementById('tr_invoice_custom_time').value = '';
    }
    closeInvoiceDateModal();
    document.getElementById('tr_invoice_mode').value = 'selected';
    if (invoiceSubmitMode === 'visible') {
        const visible = new Set(getVisiblePackageIds());
        visible.forEach(pid => setPackageChecked(pid, true));
        syncSelectedPackageInputs(visible);
    } else {
        const selected = new Set(getSelectedPackageIds());
        syncSelectedPackageInputs(selected);
    }
    document.getElementById('invoice-form')?.submit();
}

// Modal: Fatura tarihi seçimi
document.getElementById('invoiceDateModalConfirm')?.addEventListener('click', confirmInvoiceDateAndSubmit);
document.querySelectorAll('input[name="invoice_date_choice"]').forEach(function(radio) {
    radio.addEventListener('change', function() {
        const customFields = document.getElementById('invoiceDateCustomFields');
        if (customFields) customFields.style.display = this.value === 'custom' ? 'flex' : 'none';
    });
});
document.querySelector('.invoice-date-modal-backdrop')?.addEventListener('click', closeInvoiceDateModal);

function submitSelectedPackages() {
    document.getElementById('tr_invoice_mode').value = 'selected';
    const selected = new Set(getSelectedPackageIds());
    syncSelectedPackageInputs(selected);
    document.getElementById('invoice-form')?.submit();
}

function submitVisiblePackages() {
    document.getElementById('tr_invoice_mode').value = 'selected';
    const visible = new Set(getVisiblePackageIds());
    visible.forEach(pid => setPackageChecked(pid, true));
    syncSelectedPackageInputs(visible);
    document.getElementById('invoice-form')?.submit();
}

// Select all functionality (selects visible packages)
document.getElementById('selectAll')?.addEventListener('change', function() {
    const isChecked = this.checked;
    const visiblePkgs = getVisiblePackageIds();
    visiblePkgs.forEach(pid => setPackageChecked(pid, isChecked));
    updateSelectedCount();
});

// Individual checkbox handling
document.querySelectorAll('.package-checkbox').forEach(checkbox => {
    checkbox.addEventListener('change', function() {
        const pid = this.dataset.packageId;
        if (pid) {
            setPackageChecked(pid, this.checked);
        } else {
            this.closest('tr').classList.toggle('selected', this.checked);
        }
        updateSelectedCount();
    });
});

function togglePackageLines(packageId) {
    const pkgRow = document.querySelector(`#ordersTable tbody .package-row[data-package-id="${CSS.escape(packageId)}"]`);
    if (!pkgRow) return;
    const willExpand = !pkgRow.classList.contains('expanded');
    pkgRow.classList.toggle('expanded', willExpand);
    document.querySelectorAll(`.line-row[data-parent-package-id="${CSS.escape(packageId)}"]`).forEach(lr => {
        // only show if package itself is visible and expanded
        if (pkgRow.style.display === 'none') {
            lr.style.display = 'none';
        } else {
            lr.style.display = willExpand ? '' : 'none';
        }
    });
}

// Sorting
let currentSort = { column: null, direction: 'asc' };

document.querySelectorAll('#ordersTable thead th[data-sort]').forEach(th => {
    th.addEventListener('click', function() {
        const column = this.dataset.sort;
        const direction = currentSort.column === column && currentSort.direction === 'asc' ? 'desc' : 'asc';
        
        // Remove sort classes from all headers
        document.querySelectorAll('#ordersTable thead th').forEach(h => {
            h.classList.remove('sort-asc', 'sort-desc');
        });
        
        // Add sort class to current header
        this.classList.add(direction === 'asc' ? 'sort-asc' : 'sort-desc');
        
        // Sort the table
        sortTable(column, direction);
        
        currentSort = { column, direction };
    });
});

function sortTable(column, direction) {
    const tbody = document.querySelector('#ordersTable tbody');
    // Sort only package rows, keep their line rows attached
    const packageRows = Array.from(tbody.querySelectorAll('.package-row'));
    
    const columnIndex = {
        'packageId': 1,
        'orderNumber': 2,
        'customerName': 3,
        'status': 4,
        'orderDate': 5,
        'city': 6,
        'productName': 7,
        'sku': 8,
        'quantity': 9,
        'unitPrice': 10,
        'lineTotal': 11,
        'vatRate': 12,
        'cargo': 13
    };

    const numericColumns = ['quantity', 'unitPrice', 'lineTotal', 'vatRate'];
    const isNumeric = numericColumns.includes(column);

    packageRows.sort((a, b) => {
        let aVal, bVal;
        
        if (column === 'lineTotal') {
            aVal = parseFloat(a.dataset.amount) || 0;
            bVal = parseFloat(b.dataset.amount) || 0;
        } else {
            const aCell = a.cells[columnIndex[column]];
            const bCell = b.cells[columnIndex[column]];
            aVal = aCell ? aCell.textContent.trim() : '';
            bVal = bCell ? bCell.textContent.trim() : '';
            
            if (isNumeric) {
                aVal = parseFloat(aVal.replace(/[^\d,-]/g, '').replace(',', '.')) || 0;
                bVal = parseFloat(bVal.replace(/[^\d,-]/g, '').replace(',', '.')) || 0;
            }
        }

        if (isNumeric || column === 'lineTotal') {
            return direction === 'asc' ? aVal - bVal : bVal - aVal;
        } else {
            return direction === 'asc' 
                ? aVal.localeCompare(bVal, 'tr') 
                : bVal.localeCompare(aVal, 'tr');
        }
    });

    // Rebuild tbody in sorted order (package row + its line rows)
    const fragment = document.createDocumentFragment();
    packageRows.forEach(pkgRow => {
        fragment.appendChild(pkgRow);
        const pid = pkgRow.dataset.packageId || '';
        const children = Array.from(tbody.querySelectorAll(`.line-row[data-parent-package-id="${CSS.escape(pid)}"]`));
        children.forEach(ch => fragment.appendChild(ch));
    });
    tbody.appendChild(fragment);
}

// Export functionality
function exportTable(format) {
    const table = document.getElementById('ordersTable');
    // Export visible package rows (lines are details)
    const rows = Array.from(table.querySelectorAll('tbody .package-row')).filter(r => r.style.display !== 'none');
    const headers = Array.from(table.querySelectorAll('thead th')).slice(1).map(th => th.textContent.trim());
    
    let content = '';
    
    if (format === 'csv') {
        content = headers.join(';') + '\n';
        rows.forEach(row => {
            const cells = Array.from(row.cells).slice(1).map(cell => {
                let text = cell.textContent.trim().replace(/\s+/g, ' ');
                if (text.includes(';') || text.includes('"') || text.includes('\n')) {
                    text = '"' + text.replace(/"/g, '""') + '"';
                }
                return text;
            });
            content += cells.join(';') + '\n';
        });
        
        const blob = new Blob(['\ufeff' + content], { type: 'text/csv;charset=utf-8;' });
        downloadBlob(blob, 'trendyol_siparisler.csv');
    } else if (format === 'excel') {
        // Simple HTML table export for Excel
        let html = '<html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:x="urn:schemas-microsoft-com:office:excel">';
        html += '<head><meta charset="utf-8"></head><body>';
        html += '<table border="1">';
        html += '<tr>' + headers.map(h => '<th>' + h + '</th>').join('') + '</tr>';
        rows.forEach(row => {
            html += '<tr>';
            Array.from(row.cells).slice(1).forEach(cell => {
                html += '<td>' + cell.textContent.trim().replace(/\s+/g, ' ') + '</td>';
            });
            html += '</tr>';
        });
        html += '</table></body></html>';
        
        const blob = new Blob([html], { type: 'application/vnd.ms-excel;charset=utf-8;' });
        downloadBlob(blob, 'trendyol_siparisler.xls');
    }
}

function downloadBlob(blob, filename) {
    const link = document.createElement('a');
    link.href = URL.createObjectURL(blob);
    link.download = filename;
    link.click();
    URL.revokeObjectURL(link.href);
}

// Auto-apply filters on input change with debounce
let filterTimeout;
document.querySelectorAll('#tableFilters input, #tableFilters select').forEach(el => {
    if (el.closest('#trendyol-fetch-form')) return; // Skip API form inputs
    
    el.addEventListener('input', () => {
        clearTimeout(filterTimeout);
        filterTimeout = setTimeout(applyFilters, 300);
    });
    el.addEventListener('change', applyFilters);
});

// A second submit can start another worker before the first API response arrives.
// Keep one form request in flight so the shared Trendyol seller quota is not wasted.
const trendyolFetchForm = document.getElementById('trendyol-fetch-form');
if (trendyolFetchForm) {
    trendyolFetchForm.addEventListener('submit', event => {
        if (trendyolFetchForm.dataset.submitting === '1') {
            event.preventDefault();
            return;
        }
        trendyolFetchForm.dataset.submitting = '1';
        const submitter = event.submitter;
        if (submitter && document.getElementById('tr_action')?.value === 'trendyol_fetch') {
            submitter.textContent = '⏳ Trendyol bekleniyor…';
        }
        requestAnimationFrame(() => {
            trendyolFetchForm.querySelectorAll('button[type="submit"]').forEach(button => {
                button.disabled = true;
            });
        });
    });
}

document.getElementById('trPresetDelivered14')?.addEventListener('click', () => {
    const end = new Date();
    const start = new Date();
    start.setDate(start.getDate() - 13);
    const pad = (n) => String(n).padStart(2, '0');
    const iso = (d) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
    const startEl = document.getElementById('tr_start_date');
    const endEl = document.getElementById('tr_end_date');
    if (startEl) startEl.value = iso(start);
    if (endEl) endEl.value = iso(end);
    const status = document.getElementById('tr_status');
    if (status) {
        Array.from(status.options).forEach(opt => {
            opt.selected = opt.value === 'Delivered';
        });
    }
    const dateField = document.getElementById('tr_date_field');
    if (dateField) dateField.value = 'orderDate';
    const uninvoiced = document.getElementById('tr_only_uninvoiced');
    if (uninvoiced) uninvoiced.checked = true;
    document.getElementById('tr_action').value = 'trendyol_fetch';
    document.getElementById('trendyol-fetch-form')?.requestSubmit();
});

// Initial state
try { updateSelectedCount(); } catch (e) { console.warn('updateSelectedCount failed:', e); }
</script>
