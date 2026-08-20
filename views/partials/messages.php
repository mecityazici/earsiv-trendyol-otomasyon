<?php if ($message): ?>
    <div class="message <?= $messageType ?>">
        <?= htmlspecialchars($message) ?>
    </div>
<?php endif; ?>

<?php if (!is_null($result)): ?>
    <div class="message" style="background:#eef2ff;border:1px solid #c7d2fe;color:#1e1b4b;">
        <strong><?= htmlspecialchars($resultTitle) ?></strong>
        <?php if ($resultFormat === 'html'): ?>
            <textarea style="width:100%;height:240px;margin-top:10px;"><?= htmlspecialchars((string) $result) ?></textarea>
        <?php elseif ($resultFormat === 'text'): ?>
            <pre style="white-space:pre-wrap;margin-top:10px;"><?= htmlspecialchars((string) $result) ?></pre>
        <?php else: ?>
            <pre style="white-space:pre-wrap;margin-top:10px;"><?= htmlspecialchars(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) ?></pre>
        <?php endif; ?>
    </div>
<?php endif; ?>
