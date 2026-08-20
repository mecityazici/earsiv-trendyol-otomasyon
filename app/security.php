<?php
declare(strict_types=1);

/**
 * Güvenlik doktorunun yalnız dosya adları/türleri üzerinden yaptığı inceleme.
 * Dosya içerikleri okunmaz; credential veya müşteri verisi çıktıya taşınmaz.
 *
 * @return array{total:int,categories:array<string,int>}
 */
function appSecuritySensitiveArtifactSummary(string $root): array
{
    $root = rtrim($root, "\\/");
    $categories = [
        'local_config' => 0,
        'database_dump' => 0,
        'private_key' => 0,
        'debug_script' => 0,
        'runtime_document' => 0,
        'backup' => 0,
    ];

    if (!is_dir($root)) {
        return ['total' => 0, 'categories' => $categories];
    }

    $rootLength = strlen($root) + 1;
    $directory = new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS);
    $filter = new RecursiveCallbackFilterIterator(
        $directory,
        static function (SplFileInfo $entry): bool {
            if (!$entry->isDir()) {
                return true;
            }

            return !in_array($entry->getFilename(), ['.git', 'vendor', '.phpunit.cache'], true);
        }
    );

    $iterator = new RecursiveIteratorIterator(
        $filter,
        RecursiveIteratorIterator::LEAVES_ONLY,
        RecursiveIteratorIterator::CATCH_GET_CHILD
    );
    foreach ($iterator as $entry) {
        if (!$entry instanceof SplFileInfo || !$entry->isFile()) {
            continue;
        }

        $relativePath = str_replace('\\', '/', substr($entry->getPathname(), $rootLength));
        $name = $entry->getFilename();

        // Güvenli ve takip edilebilir şablon bir credential dosyası değildir.
        if ($relativePath === 'app/config.local.php.example') {
            continue;
        }
        if ($relativePath === 'app/config.local.php' || preg_match('/^\.env(?:\.|$)/i', $name)) {
            $categories['local_config']++;
        } elseif (preg_match('/\.(?:sql(?:\.gz)?|dump|sqlite3?|sqlite-(?:wal|shm|journal)|db|db-(?:wal|shm|journal))$/i', $name)) {
            $categories['database_dump']++;
        } elseif (preg_match('/\.(?:key|pem|p12|pfx)$/i', $name)) {
            $categories['private_key']++;
        } elseif (preg_match('/^(?:debug_|test_).*\.php$/i', $name)) {
            $categories['debug_script']++;
        } elseif (str_starts_with($relativePath, 'downloads/')) {
            $categories['runtime_document']++;
        } elseif (preg_match('/(?:^|[._-])(?:bak|backup|orig)(?:[._-]|$)/i', $name)) {
            $categories['backup']++;
        }
    }

    return ['total' => array_sum($categories), 'categories' => $categories];
}

/**
 * @return list<array{level:string,code:string,message:string}>
 */
function appSecurityDoctor(string $root, array $localConfig, string $appSecret): array
{
    $findings = [];
    $add = static function (string $level, string $code, string $message) use (&$findings): void {
        $findings[] = compact('level', 'code', 'message');
    };

    if ($appSecret === '') {
        $add('WARN', 'app-secret-missing', 'Uygulama şifreleme anahtarı tanımlı değil; kayıtlı servis sırları düz metin kalabilir.');
    } elseif (strlen($appSecret) < 32) {
        $add('WARN', 'app-secret-short', 'Uygulama şifreleme anahtarı önerilen 32 bayttan kısa.');
    } else {
        $add('OK', 'app-secret', 'Uygulama şifreleme anahtarı tanımlı.');
    }

    if (!function_exists('openssl_encrypt') || !in_array('aes-256-gcm', openssl_get_cipher_methods(), true)) {
        $add('ERROR', 'openssl', 'AES-256-GCM desteği bulunamadı; uygulama sırları şifrelenemez.');
    } else {
        $add('OK', 'openssl', 'AES-256-GCM desteği kullanılabilir.');
    }

    if (!empty($localConfig['debug'])) {
        $add('WARN', 'debug-enabled', 'Yerel yapılandırmada debug modu açık; üretimde kapatın.');
    } else {
        $add('OK', 'debug-disabled', 'Debug modu kapalı.');
    }

    $summary = appSecuritySensitiveArtifactSummary($root);
    if ($summary['total'] > 0) {
        $parts = [];
        foreach ($summary['categories'] as $category => $count) {
            if ($count > 0) {
                $parts[] = $category . '=' . $count;
            }
        }
        $add(
            'WARN',
            'local-artifacts',
            'Proje ağacında hassas olabilecek yerel dosyalar var (' . implode(', ', $parts) . '); içerikleri okunmadı. Web kökü dışında tutun.'
        );
    } else {
        $add('OK', 'local-artifacts', 'Proje ağacında bilinen hassas yerel dosya türü bulunmadı.');
    }

    $requiredFiles = [
        '.htaccess' => 'Apache erişim kuralı',
        'web.config' => 'IIS erişim kuralı',
        'config/nginx-security.conf.example' => 'Nginx erişim kuralı örneği',
    ];
    foreach ($requiredFiles as $relativePath => $label) {
        $path = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
        if (!is_file($path)) {
            $add('WARN', 'web-rule-missing', $label . ' bulunamadı.');
        } else {
            $add('OK', 'web-rule', $label . ' mevcut.');
        }
    }

    $gitignore = @file_get_contents($root . DIRECTORY_SEPARATOR . '.gitignore');
    if (!is_string($gitignore)
        || !str_contains($gitignore, '*.sql')
        || !str_contains($gitignore, 'app/config.local.php')
        || !str_contains($gitignore, '/downloads/')) {
        $add('ERROR', 'ignore-rules', 'Temel hassas dosya ignore kuralları eksik.');
    } else {
        $add('OK', 'ignore-rules', 'Temel hassas dosya ignore kuralları mevcut.');
    }

    $configPath = $root . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'config.local.php';
    if (PHP_OS_FAMILY !== 'Windows' && is_file($configPath)) {
        $permissions = @fileperms($configPath);
        if (is_int($permissions) && (($permissions & 0x003F) !== 0)) {
            $add('WARN', 'config-permissions', 'Yerel yapılandırma grup/diğer kullanıcılar tarafından okunabilir; izinleri 0600 yapın.');
        }
    }

    return $findings;
}
