<?php
declare(strict_types=1);

// Bu tanı aracı hiçbir koşulda HTTP endpoint'i olarak çalışmamalı.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
require_once $root . '/app/crypto.php';
require_once $root . '/app/security.php';

$localConfig = appLocalConfig();
$findings = appSecurityDoctor($root, $localConfig, appCryptoSecret());
$strict = in_array('--strict', $argv ?? [], true);
$warningCount = 0;
$errorCount = 0;

echo "Fatura Entegre guvenlik doktoru (salt-okunur)\n";
foreach ($findings as $finding) {
    echo sprintf('[%s] %s: %s', $finding['level'], $finding['code'], $finding['message']) . PHP_EOL;
    if ($finding['level'] === 'WARN') {
        $warningCount++;
    } elseif ($finding['level'] === 'ERROR') {
        $errorCount++;
    }
}

echo sprintf('Ozet: %d uyari, %d hata. Hassas dosya icerikleri okunmadi.', $warningCount, $errorCount) . PHP_EOL;

if ($errorCount > 0) {
    exit(2);
}
if ($strict && $warningCount > 0) {
    exit(1);
}
exit(0);
