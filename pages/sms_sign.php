<?php
    $lastOid = (string) ($_SESSION['gib_sms_oid'] ?? '');
    $qErr = null;
    $pendingQueue = listGibTrendyolInvoiceQueue($dbConfig, ['only_pending' => true], 500, $qErr);
    $pendingUuids = [];
    foreach ($pendingQueue as $r) {
        $u = trim((string) ($r['uuid'] ?? ''));
        if ($u !== '') $pendingUuids[] = $u;
    }
    $addUuid = strtolower(trim((string) ($_GET['add_uuid'] ?? '')));
    if ($addUuid !== '' && \Ramsey\Uuid\Uuid::isValid($addUuid) && !in_array($addUuid, $pendingUuids, true)) {
        array_unshift($pendingUuids, $addUuid);
    }
    $smsPrefill = $addUuid !== '' && \Ramsey\Uuid\Uuid::isValid($addUuid) ? $addUuid : '';
?>

<style>
    .sms-grid{
        display:grid;
        grid-template-columns: 1fr 1fr;
        gap: 16px;
        margin-bottom: 16px;
    }
    @media (max-width: 980px){
        .sms-grid{ grid-template-columns: 1fr; }
    }
    .sms-title{
        display:flex;
        gap:12px;
        align-items:flex-start;
        justify-content:space-between;
        flex-wrap:wrap;
        margin-bottom: 10px;
    }
    .sms-title h2{
        margin: 0;
        color: var(--text);
    }
    .sms-help{
        color: var(--muted);
        font-size: 13px;
        line-height: 1.5;
        margin: 6px 0 0 0;
    }
    .step-badge{
        display:inline-flex;
        align-items:center;
        justify-content:center;
        width: 28px;
        height: 28px;
        border-radius: 999px;
        background: var(--brand-700);
        color: #fff;
        font-weight: 800;
        font-size: 12px;
    }
    .step-head{
        display:flex;
        align-items:center;
        gap:10px;
        margin-bottom: 10px;
    }
    .inline-actions{
        display:flex;
        gap:10px;
        flex-wrap:wrap;
        align-items:center;
        margin-top: 10px;
    }
    .mono{
        font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, "Liberation Mono", "Courier New", monospace;
    }
    .small-note{
        display:block;
        margin-top: 8px;
        color: var(--muted);
        font-size: 12px;
        line-height: 1.4;
    }
    .queue-toolbar{
        display:flex;
        gap: 10px;
        justify-content: space-between;
        align-items: center;
        flex-wrap: wrap;
        margin-bottom: 10px;
    }
    .queue-toolbar input{
        min-width: 260px;
    }
    .queue-count{
        color: var(--muted);
        font-size: 13px;
    }
    .queue-table td{
        font-size: 13px;
    }
    .queue-table td.mono{
        font-size: 12px;
    }
    .btn-mini{
        padding: 8px 14px;
        border-radius: 10px;
        font-size: 14px;
    }
</style>

<div class="sms-title">
    <div>
        <h2>SMS Onay (İmzalama)</h2>
        <p class="sms-help">
            Taslak faturaları SMS ile onaylamak/İmzalamak için kullanılır. Trendyol’dan kestiğiniz faturaların UUID’leri otomatik kuyruğa düşer.
        </p>
    </div>
    <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;">
        <span class="sku-badge" style="padding:6px 10px;border-radius:999px;">
            Kuyruk: <strong id="queueCount"><?= (int) count($pendingUuids) ?></strong>
        </span>
        <?php if ($lastOid !== ''): ?>
            <span class="sku-badge mono" style="padding:6px 10px;border-radius:999px;">
                OID: <span id="lastOidText"><?= htmlspecialchars($lastOid) ?></span>
            </span>
        <?php endif; ?>
    </div>
</div>

<div class="sms-grid">
    <div class="filter-section">
        <div class="step-head">
            <span class="step-badge">1</span>
            <h4 style="margin:0;">SMS Doğrulama Başlat</h4>
        </div>
        <p class="sms-help" style="margin-bottom:10px;">
            GİB kayıtlı telefonunuza SMS kodu gönderir ve bir <strong>Operasyon ID</strong> üretir.
        </p>
        <form method="POST" action="">
        <?= csrfField() ?>
            <input type="hidden" name="action" value="start_sms">
            <input type="hidden" name="page" value="sms_sign">
            <div class="inline-actions">
                <button class="btn btn-primary btn-mini" type="submit">📲 SMS Gönder</button>
                <?php if ($lastOid !== ''): ?>
                    <button class="btn btn-secondary btn-mini" type="button" id="copyOidBtn">📋 OID Kopyala</button>
                <?php endif; ?>
            </div>
        </form>
        <?php if ($lastOid !== ''): ?>
            <small class="small-note">
                Son operasyon id: <span class="mono"><?= htmlspecialchars($lastOid) ?></span>
            </small>
        <?php else: ?>
            <small class="small-note">Henüz operasyon başlatılmadı.</small>
        <?php endif; ?>
    </div>

    <div class="filter-section">
        <div class="step-head">
            <span class="step-badge">2</span>
            <h4 style="margin:0;">SMS ile İmzala</h4>
        </div>
        <p class="sms-help" style="margin-bottom:10px;">
            SMS kodu + Operasyon ID + UUID listesi ile toplu imzalama yapar.
        </p>
        <form method="POST" action="" id="smsCompleteForm">
        <?= csrfField() ?>
            <input type="hidden" name="action" value="complete_sms">
            <input type="hidden" name="page" value="sms_sign">

            <div class="filter-grid">
                <div class="filter-group">
                    <label>SMS Kodu</label>
                    <input type="text" name="sms_code" required placeholder="123456" inputmode="numeric" autocomplete="one-time-code">
                </div>
                <div class="filter-group">
                    <label>Operasyon ID</label>
                    <input type="text" id="smsOid" name="sms_oid" required value="<?= htmlspecialchars($lastOid) ?>" placeholder="SMS Gönder sonrası oluşur">
                </div>
                <div class="filter-group" style="grid-column: span 2;">
                    <label>UUID Listesi (ETTN)</label>
                    <textarea id="smsUuids" name="sms_uuids" rows="5" required
                              style="width:100%;padding:12px;border:1px solid var(--border);border-radius:12px;background:var(--surface);color:var(--text);"
                              placeholder="uuid1, uuid2, uuid3"><?= htmlspecialchars($smsPrefill) ?></textarea>
                    <small class="small-note">
                        Virgül/boşluk ile ayırabilirsiniz. Seçili UUID sayısı: <strong id="uuidCount">0</strong>
                    </small>
                </div>
            </div>

            <div class="inline-actions">
                <button class="btn btn-primary btn-mini" type="submit">✅ İmzala</button>
                <button class="btn btn-secondary btn-mini" type="button" id="fillFromQueueBtn" <?= empty($pendingUuids) ? 'disabled' : '' ?>>
                    📥 Kuyruktan Doldur (<?= (int) count($pendingUuids) ?>)
                </button>
                <button class="btn btn-secondary btn-mini" type="button" id="clearUuidBtn">
                    ✖ Temizle
                </button>
            </div>
        </form>

        <?php if ($qErr): ?>
            <div style="margin-top:12px;color:var(--danger-fg);">
                Kuyruk okunamadı: <?= htmlspecialchars($qErr) ?>
            </div>
        <?php endif; ?>
    </div>
</div>

<div class="filter-section">
    <div class="queue-toolbar">
        <div>
            <h4 style="margin:0;">Kuyruk (İndirilmeyen PDF’ler)</h4>
            <div class="queue-count">Toplam: <strong><?= (int) count($pendingQueue) ?></strong></div>
        </div>
        <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;">
            <input type="text" id="queueSearch" placeholder="Paket no / UUID ara...">
        </div>
    </div>

    <?php if ($qErr): ?>
        <div style="color:var(--muted);">Kuyruk gösterilemiyor.</div>
    <?php elseif (empty($pendingQueue)): ?>
        <div style="color:var(--muted);">Kuyrukta kayıt yok.</div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="queue-table">
                <thead>
                    <tr>
                        <th style="width:160px;">Paket No</th>
                        <th style="width:360px;">UUID</th>
                        <th style="width:120px;">Satır</th>
                        <th style="width:220px;">Oluşturma</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($pendingQueue as $r): ?>
                        <?php
                            $pkg = (string) ($r['shipment_package_id'] ?? '—');
                            $uuid = (string) ($r['uuid'] ?? '');
                            $hay = strtolower($pkg . ' ' . $uuid);
                        ?>
                        <tr class="queue-row" data-hay="<?= htmlspecialchars($hay) ?>">
                            <td><strong><?= htmlspecialchars($pkg) ?></strong></td>
                            <td class="mono"><?= htmlspecialchars($uuid) ?></td>
                            <td><?= htmlspecialchars((string) ($r['line_count'] ?? '')) ?></td>
                            <td><?= htmlspecialchars((string) ($r['created_at'] ?? '')) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <small class="small-note">
            Not: “Kuyruktan Doldur” butonu tüm UUID’leri forma doldurur.
        </small>
    <?php endif; ?>
</div>

<script>
(() => {
    const uuids = <?= json_encode($pendingUuids, JSON_UNESCAPED_UNICODE) ?>;
    const btn = document.getElementById('fillFromQueueBtn');
    const textarea = document.getElementById('smsUuids');
    btn?.addEventListener('click', () => {
        textarea.value = uuids.join(', ');
        textarea.focus();
        updateUuidCount();
    });

    const clearBtn = document.getElementById('clearUuidBtn');
    clearBtn?.addEventListener('click', () => {
        textarea.value = '';
        textarea.focus();
        updateUuidCount();
    });

    const copyOidBtn = document.getElementById('copyOidBtn');
    copyOidBtn?.addEventListener('click', async () => {
        const txt = document.getElementById('lastOidText')?.textContent || '';
        if (!txt) return;
        try {
            await navigator.clipboard.writeText(txt);
            copyOidBtn.textContent = '✔ Kopyalandı';
            setTimeout(() => (copyOidBtn.textContent = '📋 OID Kopyala'), 1200);
        } catch {
            // fallback
            const input = document.createElement('input');
            input.value = txt;
            document.body.appendChild(input);
            input.select();
            document.execCommand('copy');
            document.body.removeChild(input);
        }
        // also fill operation id input if empty
        const oidInput = document.getElementById('smsOid');
        if (oidInput && !oidInput.value) oidInput.value = txt;
    });

    function updateUuidCount() {
        const countEl = document.getElementById('uuidCount');
        if (!countEl) return;
        const raw = (textarea?.value || '').trim();
        if (!raw) { countEl.textContent = '0'; return; }
        const parts = raw.split(/[\s,]+/).map(s => s.trim()).filter(Boolean);
        const unique = Array.from(new Set(parts));
        countEl.textContent = String(unique.length);
    }
    textarea?.addEventListener('input', updateUuidCount);
    updateUuidCount();

    // Queue search (preview table)
    const qSearch = document.getElementById('queueSearch');
    qSearch?.addEventListener('input', (e) => {
        const q = String(e.target.value || '').trim().toLowerCase();
        document.querySelectorAll('.queue-row').forEach(tr => {
            const hay = tr.dataset.hay || '';
            tr.style.display = (!q || hay.includes(q)) ? '' : 'none';
        });
    });
})();
</script>

