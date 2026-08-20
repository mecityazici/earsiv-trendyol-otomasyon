<!-- Belgeleri Listele -->
<h2 style="margin-bottom: 20px; color: #333;">Belgeleri Listele</h2>

<form method="GET" action="" style="margin-bottom: 20px;">
    <input type="hidden" name="page" value="list_documents">
    <div class="form-row">
        <input type="hidden" name="doc_type" value="invoice">
        <div class="form-group">
            <label>Başlangıç Tarihi</label>
            <input type="text" name="start_date" value="<?= htmlspecialchars($_GET['start_date'] ?? curdate('d/m/Y', '-30 days'), ENT_QUOTES, 'UTF-8') ?>" placeholder="dd/mm/yyyy">
        </div>
        <div class="form-group">
            <label>Bitiş Tarihi</label>
            <input type="text" name="end_date" value="<?= htmlspecialchars($_GET['end_date'] ?? curdate('d/m/Y'), ENT_QUOTES, 'UTF-8') ?>" placeholder="dd/mm/yyyy">
        </div>
        <div class="form-group">
            <label>Durum</label>
            <select name="status">
                <option value="">Tümü</option>
                <option value="signed" <?= ($_GET['status'] ?? '') === 'signed' ? 'selected' : '' ?>>Onaylandı</option>
                <option value="unsigned" <?= ($_GET['status'] ?? '') === 'unsigned' ? 'selected' : '' ?>>Onaylanmadı</option>
                <option value="deleted" <?= ($_GET['status'] ?? '') === 'deleted' ? 'selected' : '' ?>>Silinmiş</option>
            </select>
        </div>
        <div class="form-group" style="display: flex; align-items: flex-end;">
            <button type="submit" class="btn btn-primary">Listele</button>
        </div>
    </div>
    <div class="form-row">
        <div class="form-group">
            <label>Alıcı Adı</label>
            <input type="text" name="recipient_name" value="<?= htmlspecialchars($_GET['recipient_name'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
        </div>
        <div class="form-group">
            <label>Alıcı VKN/TCKN</label>
            <input type="text" name="recipient_id" value="<?= htmlspecialchars($_GET['recipient_id'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
        </div>
        <div class="form-group">
            <label>Belge No</label>
            <input type="text" name="document_id" value="<?= htmlspecialchars($_GET['document_id'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
        </div>
        <div class="form-group">
            <label>UUID (ETTN)</label>
            <input type="text" name="ettn" value="<?= htmlspecialchars($_GET['ettn'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
        </div>
    </div>
    <div class="form-row">
        <div class="form-group">
            <label>Sıralama</label>
            <select name="sort">
                <option value="desc" <?= ($_GET['sort'] ?? '') !== 'asc' ? 'selected' : '' ?>>Yeni → Eski</option>
                <option value="asc" <?= ($_GET['sort'] ?? '') === 'asc' ? 'selected' : '' ?>>Eski → Yeni</option>
            </select>
        </div>
    </div>
</form>

<?php
    $docQuery = $_GET;
    unset($docQuery['doc_page']);
    $docQuery['page'] = 'list_documents';
    $buildDocPage = static function (int $p) use ($docQuery): string {
        return '?' . http_build_query(array_merge($docQuery, ['doc_page' => $p]));
    };
    $totalPages = $documentsPerPage > 0 ? (int) ceil(max(0, $documentsTotal) / $documentsPerPage) : 1;
    if ($totalPages < 1) $totalPages = 1;
?>

<?php if (!empty($documents)): ?>
    <p style="margin:0 0 10px;color:#555;font-size:13px;">
        Toplam <?= (int) $documentsTotal ?> belge · Sayfa <?= (int) $documentsPage ?> / <?= (int) $totalPages ?>
    </p>
    <table>
        <thead>
            <tr>
                <th>Belge No</th>
                <th>Alıcı</th>
                <th>Tarih</th>
                <th>Tutar</th>
                <th>Belge Türü</th>
                <th>Onay Durumu</th>
                <th>UUID</th>
                <th>İşlem</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($documents as $doc): ?>
                <tr>
                    <td><?= htmlspecialchars($doc['belgeNumarasi'] ?? '-') ?></td>
                    <td><?= htmlspecialchars($doc['aliciUnvanAdSoyad'] ?? '-') ?></td>
                    <td><?= htmlspecialchars($doc['belgeTarihi'] ?? '-') ?></td>
                    <td>
                        <?php if (isset($doc['_tutar']) && $doc['_tutar'] !== null): ?>
                            <?= htmlspecialchars(number_format((float) $doc['_tutar'], 2, ',', '.')) ?> TL
                        <?php else: ?>
                            —
                        <?php endif; ?>
                    </td>
                    <td><?= htmlspecialchars($doc['belgeTuru'] ?? '-') ?></td>
                    <td>
                        <span class="badge <?= ($doc['onayDurumu'] ?? '') === 'Onaylandı' ? 'badge-success' : 'badge-warning' ?>">
                            <?= htmlspecialchars($doc['onayDurumu'] ?? '-') ?>
                        </span>
                    </td>
                    <td style="font-size: 11px;"><?= htmlspecialchars($doc['ettn'] ?? '-') ?></td>
                    <td style="white-space:nowrap;">
                        <?php
                            $rowUuid = trim((string) ($doc['ettn'] ?? ''));
                            $rowStatus = (string) ($doc['onayDurumu'] ?? '');
                            $rowSigned = match ($rowStatus) {
                                'Onaylandı' => '1',
                                'Onaylanmadı' => '0',
                                default => null,
                            };
                        ?>
                        <?php if ($rowUuid !== ''): ?>
                            <a href="?page=document_detail&amp;uuid=<?= rawurlencode($rowUuid) ?><?= $rowSigned !== null ? '&amp;signed=' . $rowSigned : '' ?>">Detay</a>
                            <?php if ($rowSigned !== null): ?>
                                · <a href="?page=document_html&amp;uuid=<?= rawurlencode($rowUuid) ?>&amp;signed=<?= $rowSigned ?>">HTML</a>
                                · <a href="?page=document_download&amp;uuid=<?= rawurlencode($rowUuid) ?>">İndir</a>
                            <?php endif; ?>
                            <?php if ($rowSigned === '0'): ?>
                                · <a href="?page=sms_sign&amp;add_uuid=<?= rawurlencode($rowUuid) ?>">SMS kuyruğuna ekle</a>
                            <?php endif; ?>
                            · <a href="?page=delete_document&amp;uuid=<?= rawurlencode($rowUuid) ?>">Sil</a>
                        <?php else: ?>
                            —
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
    <div style="display:flex;gap:10px;margin-top:12px;align-items:center;">
        <?php if ($documentsPage > 1): ?>
            <a class="btn" style="text-decoration:none;" href="<?= htmlspecialchars($buildDocPage($documentsPage - 1)) ?>">Önceki</a>
        <?php endif; ?>
        <?php if ($documentsPage < $totalPages): ?>
            <a class="btn btn-primary" style="text-decoration:none;" href="<?= htmlspecialchars($buildDocPage($documentsPage + 1)) ?>">Sonraki</a>
        <?php endif; ?>
    </div>
<?php else: ?>
    <p style="text-align: center; padding: 40px; color: #666;">Belge bulunamadı.</p>
<?php endif; ?>
