<?php

use Mlevent\Fatura\Exceptions\FaturaException;
use Mlevent\Fatura\Exceptions\BadResponseException;
use Mlevent\Fatura\Exceptions\DraftCorrelationException;
use Mlevent\Fatura\Exceptions\DraftPreflightException;
use Mlevent\Fatura\Exceptions\DraftRejectedException;
use Mlevent\Fatura\Models\InvoiceModel;

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/manual_invoice.php';
require_once __DIR__ . '/automation/integrity.php';
require_once __DIR__ . '/gib_document_view.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $page = $_POST['page'] ?? $page;
    $action = $_POST['action'] ?? '';
}

// ============================================================
//   AUTH action handlers (login, logout, setup_admin)
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'do_setup_admin') {
    try {
        if (!authCsrfCheck($_POST['csrf_token'] ?? null)) {
            throw new RuntimeException('Geçersiz oturum (CSRF). Sayfayı yenileyip tekrar deneyin.');
        }
        $pdoErr = null;
        $pdo = getTrendyolPdo($dbConfig, $pdoErr);
        if (!$pdo) {
            throw new RuntimeException('DB hatası: ' . $pdoErr);
        }
        // Already has user? Block.
        if (authHasAnyUser($pdo)) {
            throw new RuntimeException('Admin zaten oluşturulmuş, bu sayfa kapalı.');
        }
        $username = trim((string) ($_POST['username'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');
        $confirm = (string) ($_POST['password_confirm'] ?? '');
        if ($password !== $confirm) {
            throw new RuntimeException('Parolalar eşleşmiyor.');
        }
        $createErr = null;
        if (!authCreateUser($pdo, $username, $password, $createErr)) {
            throw new RuntimeException($createErr ?: 'Admin oluşturulamadı.');
        }
        // Auto-login the newly created admin
        authAttemptLogin($pdo, $username, $password);
        header('Location: index.php');
        exit;
    } catch (Exception $e) {
        $message = $e->getMessage();
        $messageType = 'error';
        $page = 'setup_admin';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'do_login') {
    try {
        if (!authCsrfCheck($_POST['csrf_token'] ?? null)) {
            throw new RuntimeException('Geçersiz oturum (CSRF). Sayfayı yenileyip tekrar deneyin.');
        }
        $pdoErr = null;
        $pdo = getTrendyolPdo($dbConfig, $pdoErr);
        if (!$pdo) {
            throw new RuntimeException('DB hatası: ' . $pdoErr);
        }
        $username = trim((string) ($_POST['username'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');
        $lockReason = null;
        if (!authAttemptLogin($pdo, $username, $password, $lockReason)) {
            usleep(500000);
            throw new RuntimeException($lockReason ?? 'Kullanıcı adı veya parola hatalı.');
        }
        header('Location: index.php');
        exit;
    } catch (Exception $e) {
        $message = $e->getMessage();
        $messageType = 'error';
        $page = 'login';
    }
}

// Logout yalnızca POST + CSRF ile: GET ile logout, index.php CSRF geçidini atlayıp
// <img src="?action=do_logout"> gibi bir istekle admini zorla çıkışa zorlanabiliyordu.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'do_logout') {
    authLogout();
    header('Location: index.php?page=login');
    exit;
}

// Trendyol ayarları kaydet
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'trendyol_save') {
    $trendyolSellerId = trim((string) ($_POST['tr_seller_id'] ?? ''));
    $trendyolPrev = $config['trendyol'] ?? [];
    $trendyolApiKey = trim((string) ($_POST['tr_api_key'] ?? ''));
    $trendyolApiSecret = trim((string) ($_POST['tr_api_secret'] ?? ''));

    // Form artık anahtarları HTML'e geri basmıyor; boş gelen alan "değiştirme"
    // demektir ve kayıtlı değer korunur (gib_save ile aynı davranış).
    if ($trendyolApiKey === '') {
        $trendyolApiKey = (string) ($trendyolPrev['apiKey'] ?? '');
    }
    if ($trendyolApiSecret === '') {
        $trendyolApiSecret = (string) ($trendyolPrev['apiSecret'] ?? '');
    }

    $config['trendyol'] = [
        'baseUrl' => trim((string) ($_POST['tr_base_url'] ?? $config['trendyol']['baseUrl'])),
        'sellerId' => $trendyolSellerId,
        'apiKey' => $trendyolApiKey,
        'apiSecret' => $trendyolApiSecret,
        'userAgent' => trendyolNormalizeUserAgent($trendyolSellerId, $_POST['tr_user_agent'] ?? ''),
    ];
    $saveError = null;
    if ($trendyolApiKey === '' || $trendyolApiSecret === '') {
        $message = 'Trendyol API Key ve API Secret zorunludur.';
        $messageType = 'error';
    } elseif (saveTrendyolConfig($dbConfig, $config['trendyol'], $saveError)) {
        $message = 'Trendyol ayarları kaydedildi.';
        $messageType = 'success';
    } else {
        $detail = $saveError ? ' Hata: ' . $saveError : '';
        $message = 'Trendyol ayarları kaydedilemedi. MySQL bağlantısını kontrol edin.' . $detail;
        $messageType = 'error';
    }
}

// GİB ayarları kaydet
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'gib_save') {
    try {
        $mode = strtolower(trim((string) ($_POST['gi_mode'] ?? ($config['mode'] ?? 'test'))));
        if (!in_array($mode, ['test', 'prod'], true)) {
            $mode = 'test';
        }
        $username = trim((string) ($_POST['gi_username'] ?? ''));
        $password = trim((string) ($_POST['gi_password'] ?? ''));

        // If fields are left empty, keep existing values (so user doesn't need to retype every time)
        if ($username === '') {
            $username = (string) ($config['username'] ?? '');
        }
        if ($password === '') {
            $password = (string) ($config['password'] ?? '');
        }

        if ($mode === 'prod') {
            if ($username === '' || $password === '') {
                throw new RuntimeException('PROD mod için GİB kullanıcı kodu ve parola zorunludur.');
            }
        }

        $config['mode'] = $mode;
        $config['username'] = $username;
        $config['password'] = $password;

        $saveError = null;
        if (saveGibConfig($dbConfig, [
            'mode' => $mode,
            'username' => $username,
            'password' => $password,
        ], $saveError)) {
            // Re-check login immediately so UI can show a status indicator
            $loginErrors = $loginErrors ?? [];
            $gibInvoice = createGib(\Mlevent\Fatura\Enums\DocumentType::Invoice, $config, $loginErrors['invoice']);

            if ($gibInvoice && $gibInvoice->getToken() !== '') {
                $message = 'GİB ayarları kaydedildi ve bağlantı aktif.';
                $messageType = 'success';
            } else {
                $message = 'GİB ayarları kaydedildi fakat bağlantı kurulamadı: ' . (string) ($loginErrors['invoice'] ?? 'Bilinmeyen hata');
                $messageType = 'error';
            }
        } else {
            $detail = $saveError ? ' Hata: ' . $saveError : '';
            $message = 'GİB ayarları kaydedilemedi. MySQL bağlantısını kontrol edin.' . $detail;
            $messageType = 'error';
        }
    } catch (Exception $e) {
        $message = 'GİB ayarları hatası: ' . $e->getMessage();
        $messageType = 'error';
    }
}

// Trendyol fatura PDF temizleme (yerel dosyaları sil)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'trendyol_delete_invoice_files') {
    try {
        // Best-effort: remove time limit for this request.
        @set_time_limit(0);
        @ini_set('max_execution_time', '0');

        $sourceDir = trim((string) ($_POST['tr_source_dir'] ?? (__DIR__ . '/../downloads/gib_pdfs')));
        $selectedFiles = $_POST['files'] ?? [];
        if (!is_array($selectedFiles)) $selectedFiles = [];
        if (empty($selectedFiles)) {
            throw new RuntimeException('Lütfen silmek için en az bir PDF seçin.');
        }
        if ($sourceDir === '' || !is_dir($sourceDir)) {
            throw new RuntimeException('PDF dizini bulunamadı: ' . $sourceDir);
        }

        $sourceReal = realpath($sourceDir) ?: $sourceDir;
        $sourceReal = rtrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $sourceReal), DIRECTORY_SEPARATOR);

        $results = [
            'deleted' => [],
            'failed' => [],
        ];

        foreach ($selectedFiles as $base) {
            $base = basename((string) $base);
            if (!preg_match('/^\d+\.pdf$/i', $base)) {
                $results['failed'][] = ['file' => $base, 'error' => 'Dosya adı paketNo.pdf formatında olmalı.'];
                continue;
            }
            $full = $sourceReal . DIRECTORY_SEPARATOR . $base;
            $real = realpath($full);
            if ($real === false) {
                $results['failed'][] = ['file' => $base, 'error' => 'Dosya bulunamadı.'];
                continue;
            }
            $realNorm = rtrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $real), DIRECTORY_SEPARATOR);
            // Safety: ensure file is under source directory
            if (stripos($realNorm, $sourceReal . DIRECTORY_SEPARATOR) !== 0) {
                $results['failed'][] = ['file' => $base, 'error' => 'Güvenlik: dosya izin verilen dizinin dışında.'];
                continue;
            }
            if (!is_file($realNorm)) {
                $results['failed'][] = ['file' => $base, 'error' => 'Dosya bulunamadı.'];
                continue;
            }
            if (!@unlink($realNorm)) {
                $results['failed'][] = ['file' => $base, 'error' => 'Dosya silinemedi. (Yetki/kilit?)'];
                continue;
            }
            $results['deleted'][] = ['file' => $base];
        }

        setResult($result, $resultTitle, $resultFormat, $results, 'PDF Temizleme Sonucu');
        $message = 'PDF temizleme tamamlandı. Silinen: ' . count($results['deleted']) . ', Hatalı: ' . count($results['failed']);
        $messageType = empty($results['failed']) ? 'success' : 'error';
    } catch (Exception $e) {
        $message = 'PDF temizleme hatası: ' . $e->getMessage();
        $messageType = 'error';
    }
}

// Trendyol fatura dosyası gönderme
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'trendyol_upload_invoice_files') {
    try {
        // Large bulk uploads can exceed PHP max_execution_time (often 120s in XAMPP).
        // Best-effort: remove time limit for this request.
        @set_time_limit(0);
        @ini_set('max_execution_time', '0');

        $sourceDir = trim((string) ($_POST['tr_source_dir'] ?? (__DIR__ . '/../downloads/gib_pdfs')));
        $selectedFiles = $_POST['files'] ?? [];
        // Micro fields removed from UI (not used)
        $invoiceNumbers = [];
        $invoiceDates = [];
        $baseUrlChoice = trim((string) ($_POST['tr_invoice_base_url'] ?? ''));
        if ($baseUrlChoice !== '' && in_array($baseUrlChoice, ['https://apigw.trendyol.com', 'https://stageapigw.trendyol.com'], true)) {
            // override only for this request; do not persist to DB
            $config['trendyol']['baseUrl'] = $baseUrlChoice;
        }

        if (!is_array($selectedFiles)) $selectedFiles = [];
        if (!is_array($invoiceNumbers)) $invoiceNumbers = [];
        if (!is_array($invoiceDates)) $invoiceDates = [];

        if (empty($selectedFiles)) {
            throw new RuntimeException('Lütfen en az bir PDF seçin.');
        }
        if ($sourceDir === '' || !is_dir($sourceDir)) {
            throw new RuntimeException('PDF dizini bulunamadı: ' . $sourceDir);
        }

        $allowedMime = [
            'application/pdf' => 'pdf',
        ];
        $maxBytes = 10 * 1024 * 1024; // 10MB

        $results = [
            'success' => [],
            'failed' => [],
        ];

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $today = new DateTimeImmutable('today', new DateTimeZone('Europe/Istanbul'));

        foreach ($selectedFiles as $base) {
            $base = basename((string) $base);
            if (!preg_match('/^\d+\.pdf$/i', $base)) {
                $results['failed'][] = ['file' => $base, 'error' => 'Dosya adı paketNo.pdf formatında olmalı.'];
                continue;
            }
            $shipmentPackageId = (string) pathinfo($base, PATHINFO_FILENAME);
            $fullPath = rtrim($sourceDir, "\\/") . DIRECTORY_SEPARATOR . $base;
            if (!is_file($fullPath)) {
                $results['failed'][] = ['shipmentPackageId' => $shipmentPackageId, 'error' => 'Dosya bulunamadı: ' . $base];
                continue;
            }
            $size = (int) (filesize($fullPath) ?: 0);
            if ($size <= 0) {
                $results['failed'][] = ['shipmentPackageId' => $shipmentPackageId, 'error' => 'Dosya boş görünüyor.'];
                continue;
            }
            if ($size > $maxBytes) {
                $results['failed'][] = ['shipmentPackageId' => $shipmentPackageId, 'error' => 'Dosya boyutu 10MB sınırını aşıyor.'];
                continue;
            }
            $mime = $finfo->file($fullPath) ?: 'application/octet-stream';
            if (!isset($allowedMime[$mime])) {
                $results['failed'][] = [
                    'shipmentPackageId' => $shipmentPackageId,
                    'error' => 'Dosya türü (' . $mime . ') desteklenmiyor. Desteklenen dosya türleri: application/pdf'
                ];
                continue;
            }

            $invNo = null;
            $invDate = null;

            $apiErr = null;
            $resp = uploadTrendyolSellerInvoiceFile(
                $config,
                $shipmentPackageId,
                $fullPath,
                $mime,
                $base,
                $invNo,
                $invDate,
                $apiErr
            );
            if ($resp === null) {
                $results['failed'][] = ['shipmentPackageId' => $shipmentPackageId, 'error' => $apiErr ?: 'Trendyol API hatası'];
                continue;
            }
            // Persist local "uploaded" marker so uninvoiced filtering works even if Trendyol status updates lag.
            $upErr = null;
            upsertTrendyolInvoiceUpload(
                $dbConfig,
                (int) $shipmentPackageId,
                (string) ($config['trendyol']['baseUrl'] ?? ''),
                $base,
                $resp,
                $upErr
            );
            if ($upErr) {
                // Don't fail upload, just record warning in response
                $resp['_localSaveWarning'] = $upErr;
            }
            $results['success'][] = [
                'shipmentPackageId' => $shipmentPackageId,
                'filename' => $base,
                'response' => $resp,
            ];
        }

        setResult($result, $resultTitle, $resultFormat, $results, 'Trendyol Fatura Dosyası Sonucu');
        $message = 'Yükleme tamamlandı. Başarılı: ' . count($results['success']) . ', Hatalı: ' . count($results['failed']);
        $messageType = empty($results['failed']) ? 'success' : 'error';
    } catch (Exception $e) {
        $message = 'Fatura dosyası gönderme hatası: ' . $e->getMessage();
        $messageType = 'error';
    }
}

// Fatura oluşturma
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'create_invoice') {
    $manualInvoiceToken = trim((string) ($_POST['invoice_request_token'] ?? ''));
    $manualInvoiceTokenClaimed = false;
    $manualSessionResumed = false;
    $manualDurableClaimed = false;
    $manualGibCallStarted = false;
    $manualAccountKey = gibManualInvoiceAccountKey($config, $gibInvoice);
    $serverUuid = '';
    try {
        if (!$gibInvoice) {
            throw new RuntimeException('GİB bağlantısı kurulamadı.');
        }
        $invoiceData = [
            'tarih'           => $_POST['tarih'] ?? date('d/m/Y'),
            'saat'            => $_POST['saat'] ?? date('H:i:s'),
            'vknTckn'         => $_POST['vknTckn'] ?? '',
            'vergiDairesi'    => $_POST['vergiDairesi'] ?? '',
            'aliciUnvan'      => $_POST['aliciUnvan'] ?? '',
            'aliciAdi'        => $_POST['aliciAdi'] ?? '',
            'aliciSoyadi'     => $_POST['aliciSoyadi'] ?? '',
            'adres'           => $_POST['adres'] ?? '',
            'mahalleSemtIlce' => $_POST['mahalleSemtIlce'] ?? '',
            'sehir'           => $_POST['sehir'] ?? 'Bursa',
            'ulke'            => $_POST['ulke'] ?? 'Türkiye',
        ];

        $malHizmetListe = [];
        if (isset($_POST['malHizmet']) && is_array($_POST['malHizmet'])) {
            foreach ($_POST['malHizmet'] as $index => $malHizmet) {
                if (!empty($malHizmet)) {
                    $malHizmetListe[] = [
                        'malHizmet'    => $malHizmet,
                        'birimFiyat'   => floatval($_POST['birimFiyat'][$index] ?? 0),
                        'miktar'       => floatval($_POST['miktar'][$index] ?? 1),
                        'kdvOrani'     => floatval($_POST['kdvOrani'][$index] ?? 18),
                        'iskontoOrani' => floatval($_POST['iskontoOrani'][$index] ?? 0),
                    ];
                }
            }
        }
        $invoiceData['malHizmetListe'] = $malHizmetListe;
        $invoiceData['vknTckn'] = preg_replace(
            '/\s+/u',
            '',
            trim((string) ($invoiceData['vknTckn'] ?? ''))
        ) ?? '';
        if (!automationIsValidVknTckn($invoiceData['vknTckn'])) {
            throw new DraftPreflightException(
                'Alici VKN/TCKN bilgisi 10 veya 11 rakam olmali; GIB taslak istegi gonderilmedi.'
            );
        }
        $manualPayloadHash = manualInvoiceCanonicalPayloadHash($invoiceData);
        $invoice = InvoiceModel::new($invoiceData);

        // Claim only after all local connection/model validation, immediately
        // before createDraft. Session claim is flushed, then an account-wide DB
        // barrier survives cookie loss, session GC and worker crashes.
        $requestClaim = manualInvoiceClaimRequestToken(
            $manualInvoiceToken,
            $manualPayloadHash,
            $manualAccountKey
        );
        $manualInvoiceTokenClaimed = $requestClaim['status'] === 'claimed';
        $manualSessionResumed = !empty($requestClaim['resumed']);

        // Even a session-level completed replay must be confirmed by the
        // current GIB account's durable record. Session data alone is not fiscal
        // evidence and may outlive an account switch or a verified deletion.
        $durableError = null;
        if ($requestClaim['status'] === 'completed') {
            $durableClaim = findCompletedGibManualInvoiceClaim(
                $dbConfig,
                $manualAccountKey,
                $manualInvoiceToken,
                $manualPayloadHash,
                $durableError
            );
        } else {
            $durableClaim = beginGibManualInvoiceClaim(
                $dbConfig,
                $manualAccountKey,
                $manualInvoiceToken,
                $manualPayloadHash,
                $durableError
            );
        }
        if ($durableClaim === null) {
            if ($manualInvoiceTokenClaimed) {
                if ($manualSessionResumed) {
                    manualInvoiceMarkUncertainRequestToken(
                        $manualInvoiceToken,
                        $durableError ?? 'DB claim kilitli.',
                        $manualAccountKey
                    );
                } else {
                    manualInvoiceReleaseRequestToken(
                        $manualInvoiceToken,
                        $durableError ?? 'DB claim alinamadi.',
                        $manualAccountKey
                    );
                }
                $manualInvoiceTokenClaimed = false;
            }
            throw new RuntimeException($durableError ?? 'Kalici manuel fatura claim alinamadi.');
        }

        if ($durableClaim['status'] === 'completed') {
            $sessionUuid = trim((string) ($requestClaim['uuid'] ?? ''));
            if ($requestClaim['status'] === 'completed'
                && ($sessionUuid === '' || !hash_equals($sessionUuid, $durableClaim['uuid']))) {
                throw new RuntimeException('Oturum ve kalici manuel claim UUID degerleri uyusmuyor.');
            }
            manualInvoiceCompleteRequestToken(
                $manualInvoiceToken,
                $durableClaim['uuid'],
                $manualAccountKey
            );
            $manualInvoiceTokenClaimed = false;
            $message = 'Bu fatura istegi daha once basariyla tamamlandi. UUID: ' . $durableClaim['uuid'];
            $messageType = 'success';
        } else {
            if ($requestClaim['status'] === 'completed') {
                $releaseError = null;
                releaseGibManualInvoiceClaim(
                    $dbConfig,
                    $manualAccountKey,
                    $manualInvoiceToken,
                    $releaseError
                );
                throw new RuntimeException(
                    'Tamamlanmis oturum anahtarinin kalici GIB kaniti bulunamadi; sayfayi yenileyin.'
                );
            }
            if ($manualSessionResumed) {
                // A legacy/restored session may remember an uncertain external
                // mutation while its durable DB row is missing. Preserve the
                // newly created row as an account-wide uncertain barrier; a
                // browser/session loss must not make the old mutation retryable.
                $markError = null;
                markGibManualInvoiceClaimUncertain(
                    $dbConfig,
                    $manualAccountKey,
                    $manualInvoiceToken,
                    null,
                    'Oturumda eski/belirsiz islem var fakat onceki kalici DB kaniti bulunamadi.',
                    $markError
                );
                manualInvoiceMarkUncertainRequestToken(
                    $manualInvoiceToken,
                    'Oturum belirsizligi kalici DB bariyerine aktarildi.'
                        . ($markError ? ' DB uyarisi: ' . $markError : ''),
                    $manualAccountKey
                );
                $manualInvoiceTokenClaimed = false;
                throw new RuntimeException(
                    'Eski/belirsiz manuel fatura oturumu kalici DB kanitiyla eslesmedi; GIB portali '
                    . 'uzlastirilmadan tekrar gondermeyin. Uzlastirma anahtari: ' . $manualInvoiceToken . '.'
                    . ($markError ? ' Kalici bariyer uyarisi: ' . $markError : '')
                );
            }
            $manualDurableClaimed = true;
            $manualGibCallStarted = true;
            if (!$gibInvoice->createDraft($invoice)) {
                throw new RuntimeException('GİB taslak oluşturma işlemini doğrulamadı.');
            }
            $serverUuid = trim((string) $invoice->getUuid());
            if ($serverUuid === '') {
                throw new RuntimeException('GIB sunucu UUIDsi alinamadi. Ayni istegi tekrar gondermeyin.');
            }
            $completeError = null;
            if (!completeGibManualInvoiceClaim(
                $dbConfig,
                $manualAccountKey,
                $manualInvoiceToken,
                $serverUuid,
                $completeError
            )) {
                throw new RuntimeException(
                    'GIB taslagi olustu (UUID: ' . $serverUuid
                    . ') fakat kalici manuel claim tamamlanamadi: ' . ($completeError ?? '?')
                );
            }
            $manualDurableClaimed = false;
            manualInvoiceCompleteRequestToken($manualInvoiceToken, $serverUuid, $manualAccountKey);
            $message = 'Fatura başarıyla oluşturuldu! UUID: ' . $serverUuid;
            $messageType = 'success';
        }
    } catch (DraftPreflightException $e) {
        $durableReleased = true;
        $releaseError = null;
        if ($manualDurableClaimed) {
            $durableReleased = releaseGibManualInvoiceClaim(
                $dbConfig,
                $manualAccountKey,
                $manualInvoiceToken,
                $releaseError
            );
        }
        if ($manualInvoiceTokenClaimed) {
            if ($durableReleased) {
                manualInvoiceReleaseRequestToken($manualInvoiceToken, $e->getMessage(), $manualAccountKey);
            } else {
                manualInvoiceMarkUncertainRequestToken(
                    $manualInvoiceToken,
                    $releaseError ?? 'Kalici preflight claim serbest birakilamadi.',
                    $manualAccountKey
                );
            }
        }
        $message = 'Hata: ' . $e->getMessage();
        if ($durableReleased) {
            $message .= ' (GIB istegi gonderilmedi; form guvenle yeniden denenebilir.)';
        } else {
            $message .= ' GIB istegi gonderilmedi ancak yerel claim serbest birakilamadi; '
                . 'formu tekrar gondermeyin: ' . ($releaseError ?? 'bilinmeyen DB hatasi');
        }
        $messageType = 'error';
    } catch (FaturaException $e) {
        if ($manualInvoiceTokenClaimed) {
            $markError = null;
            if ($manualDurableClaimed) {
                markGibManualInvoiceClaimUncertain(
                    $dbConfig,
                    $manualAccountKey,
                    $manualInvoiceToken,
                    null,
                    $e->getMessage(),
                    $markError
                );
            }
            manualInvoiceMarkUncertainRequestToken($manualInvoiceToken, $e->getMessage(), $manualAccountKey);
        }
        $message = 'Hata: ' . $e->getMessage()
            . ($manualGibCallStarted
                ? ' Ayni faturayi tekrar gondermeyin; uzlastirma anahtari: ' . $manualInvoiceToken . '.'
                : '');
        $messageType = 'error';
    } catch (Throwable $e) {
        if ($manualInvoiceTokenClaimed) {
            if ($manualDurableClaimed && $manualGibCallStarted) {
                $markError = null;
                markGibManualInvoiceClaimUncertain(
                    $dbConfig,
                    $manualAccountKey,
                    $manualInvoiceToken,
                    isset($serverUuid) && $serverUuid !== '' ? $serverUuid : null,
                    $e->getMessage(),
                    $markError
                );
                manualInvoiceMarkUncertainRequestToken($manualInvoiceToken, $e->getMessage(), $manualAccountKey);
            } else {
                if ($manualDurableClaimed) {
                    $releaseError = null;
                    releaseGibManualInvoiceClaim($dbConfig, $manualAccountKey, $manualInvoiceToken, $releaseError);
                }
                manualInvoiceReleaseRequestToken($manualInvoiceToken, $e->getMessage(), $manualAccountKey);
            }
        }
        $message = 'Hata: ' . $e->getMessage()
            . ($manualGibCallStarted
                ? ' Ayni faturayi tekrar gondermeyin; uzlastirma anahtari: ' . $manualInvoiceToken . '.'
                : '');
        $messageType = 'error';
    }
}

// Belge detayları
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'get_document') {
    try {
        if (!$gibInvoice) {
            throw new RuntimeException('GİB bağlantısı kurulamadı.');
        }
        $view = fetchGibDocumentView(
            $gibInvoice,
            $_POST['doc_uuid'] ?? '',
            $_POST['doc_signed'] ?? ''
        );
        setResult(
            $result,
            $resultTitle,
            $resultFormat,
            $view['data'],
            $view['title'],
            $view['format']
        );
        if ($view['fallback']) {
            $message = 'GİB düzenleme detayını döndürmedi; salt-okunur belge görünümü gösteriliyor.'
                . ($view['detailErrorCode'] !== null
                    ? ' GİB hata kodu: ' . $view['detailErrorCode'] . '.'
                    : '');
            $messageType = 'warning';
        }
    } catch (Exception $e) {
        $message = 'Hata: ' . $e->getMessage();
        $messageType = 'error';
    }
}

// HTML çıktı
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'get_html') {
    try {
        if (!$gibInvoice) {
            throw new RuntimeException('GİB bağlantısı kurulamadı.');
        }
        $uuidInput = $_POST['doc_uuid'] ?? '';
        if (!is_string($uuidInput)) {
            throw new InvalidArgumentException('UUID değeri geçersiz.');
        }
        $uuid = trim($uuidInput);
        $signedInput = $_POST['doc_signed'] ?? '';
        if (!is_string($signedInput) || !in_array($signedInput, ['0', '1'], true)) {
            throw new InvalidArgumentException('Onay durumu geçersiz.');
        }
        $signed = $signedInput === '1';
        $html = $gibInvoice->getHtml($uuid, $signed);
        setResult($result, $resultTitle, $resultFormat, $html, 'Belge HTML Çıktısı', 'html');
    } catch (Exception $e) {
        $message = 'Hata: ' . $e->getMessage();
        $messageType = 'error';
    }
}

// Belge indirme URL
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'get_download_url') {
    try {
        if (!$gibInvoice) {
            throw new RuntimeException('GİB bağlantısı kurulamadı.');
        }
        $uuid = trim($_POST['doc_uuid'] ?? '');
        $signed = ($_POST['doc_signed'] ?? '1') === '1';
        $url = $gibInvoice->getDownloadURL($uuid, $signed);
        setResult($result, $resultTitle, $resultFormat, ['downloadUrl' => $url], 'Belge İndirme Adresi');
    } catch (Exception $e) {
        $message = 'Hata: ' . $e->getMessage();
        $messageType = 'error';
    }
}

// Belgeyi diske kaydet
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'save_to_disk') {
    try {
        if (!$gibInvoice) {
            throw new RuntimeException('GİB bağlantısı kurulamadı.');
        }
        $uuid = trim($_POST['doc_uuid'] ?? '');
        $dir = trim($_POST['save_dir'] ?? '') ?: null;
        $file = trim($_POST['save_file'] ?? '') ?: null;
        $savedPath = $gibInvoice->saveToDisk($uuid, $dir, $file);
        setResult($result, $resultTitle, $resultFormat, ['path' => $savedPath], 'Belge Diske Kaydedildi');
    } catch (Exception $e) {
        $message = 'Hata: ' . $e->getMessage();
        $messageType = 'error';
    }
}

// Belge sil
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'delete_draft') {
    $deleteLockPdo = null;
    $deleteLockHeld = false;
    try {
        if (!$gibInvoice) {
            throw new RuntimeException('GİB bağlantısı kurulamadı.');
        }
        $uuids = parseUuidList($_POST['delete_uuids'] ?? '');
        $packageLinks = parseGibTrendyolDeletionPackageLinks(
            (string) ($_POST['delete_package_links'] ?? ''),
            $uuids
        );
        $manualRequestLinks = parseGibManualDeletionRequestLinks(
            (string) ($_POST['delete_manual_links'] ?? ''),
            $uuids
        );
        $normalizeError = null;
        $normalizedDeletion = normalizeGibTrendyolDeletionInputs($uuids, $packageLinks, $normalizeError);
        if ($normalizedDeletion === null) {
            throw new RuntimeException($normalizeError ?? 'Silme UUID listesi gecersiz.');
        }
        $uuids = $normalizedDeletion['uuids'];
        $packageLinks = $normalizedDeletion['links'];
        $deleteManualAccountKey = gibManualInvoiceAccountKey($config, $gibInvoice);
        $reason = $_POST['delete_reason'] ?? 'Hatalı İşlem';

        // Serialize with automation workers. Durable claim/order checks below
        // also cover manual Trendyol creation, which does not use this lock.
        require_once __DIR__ . '/automation/db.php';
        $lockError = null;
        $deleteLockPdo = getTrendyolPdo($dbConfig, $lockError);
        if (!$deleteLockPdo) {
            throw new RuntimeException('Yerel idempotency DB kontrolu yapilamadi: ' . ($lockError ?? '?'));
        }
        if (!automationAcquireLock($deleteLockPdo, 15)) {
            throw new RuntimeException('Otomasyon halen islem yurutuyor; aktif taslak silinmedi. Birazdan tekrar deneyin.');
        }
        $deleteLockHeld = true;

        $safetyError = null;
        if (!assertGibTrendyolDraftDeletionSafe($dbConfig, $uuids, $packageLinks, $safetyError)) {
            throw new RuntimeException(
                'GIB silme oncesi yerel guvenlik kontrolu basarisiz; uzak taslaga dokunulmadi: '
                . ($safetyError ?? '?')
            );
        }
        if (!assertGibManualDraftDeletionSafe(
            $dbConfig,
            $uuids,
            $manualRequestLinks,
            $deleteManualAccountKey,
            $safetyError
        )) {
            throw new RuntimeException(
                'GIB silme oncesi manuel claim kontrolu basarisiz; uzak taslaga dokunulmadi: '
                . ($safetyError ?? '?')
            );
        }
        if ($gibInvoice->deleteDraft($uuids, $reason)) {
            $deletedCount = $gibInvoice->rowCount();
            $expectedCount = count($uuids);
            if ($deletedCount !== $expectedCount) {
                throw new RuntimeException(
                    "GIB {$deletedCount}/{$expectedCount} taslak sildigini bildirdi; yerel yeniden kesim kilitleri korunuyor."
                );
            }
            $cleanupError = null;
            $reconciledCount = 0;
            $localReconciled = clearGibTrendyolInvoiceEvidenceAfterVerifiedDeletion(
                $dbConfig,
                $uuids,
                $cleanupError,
                $packageLinks,
                $reconciledCount,
                $manualRequestLinks,
                $deleteManualAccountKey
            );
            $message = 'Belge silme başarılı. Adet: ' . $deletedCount;
            if ($localReconciled) {
                $sessionReconcileWarning = null;
                try {
                    manualInvoiceReconcileDeletedRequestTokens(
                        $uuids,
                        $manualRequestLinks,
                        $deleteManualAccountKey
                    );
                } catch (Throwable $sessionError) {
                    $sessionReconcileWarning = $sessionError->getMessage();
                }
                if ($reconciledCount > 0) {
                    $message .= " (yerel mali/idempotency kaniti uzlastirildi: {$reconciledCount} kayit).";
                } else {
                    $message .= ' (bu UUID icin eslesen yerel mali/idempotency kilidi bulunmadi).';
                }
                if ($sessionReconcileWarning !== null) {
                    $message .= ' Tarayici oturum izi guncellenemedi; silmeyi tekrarlamayin, sayfayi yenileyin: '
                        . $sessionReconcileWarning;
                    $messageType = 'error';
                } else {
                    $messageType = 'success';
                }
            } else {
                // Remote deletion already succeeded; never claim it failed or
                // invite a second delete. Local evidence remains fail-closed.
                $message .= ' Ancak yerel idempotency kayıtları uzlaştırılamadı; yeniden kesim kilitli kaldı: '
                    . ($cleanupError ?? 'bilinmeyen DB hatası');
                $messageType = 'error';
            }
        } else {
            throw new RuntimeException('GİB belge silme işlemini doğrulamadı; yerel kayıtlar korunuyor.');
        }
    } catch (Exception $e) {
        $message = 'Hata: ' . $e->getMessage();
        $messageType = 'error';
    } finally {
        if ($deleteLockHeld && $deleteLockPdo instanceof PDO) {
            automationReleaseLock($deleteLockPdo);
        }
    }
}

// Trendyol sipariş paketleri
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'trendyol_fetch') {
    // Fetching day-by-day / all pages can take long; avoid 120s timeout.
    @set_time_limit(0);
    @ini_set('max_execution_time', '0');

    $dateField = ($_POST['tr_date_field'] ?? 'orderDate') === 'lastModifiedDate'
        ? 'lastModifiedDate'
        : 'orderDate';
    $dateRangeError = $dateField === 'lastModifiedDate'
        ? validateTrendyolStreamDateRange(
            $_POST['tr_start_date'] ?? '',
            $_POST['tr_end_date'] ?? ''
        )
        : validateTrendyolLegacyDateRange(
            $_POST['tr_start_date'] ?? '',
            $_POST['tr_end_date'] ?? ''
        );
    if ($dateRangeError !== null) {
        $message = 'Trendyol tarih hatası: ' . $dateRangeError;
        $messageType = 'error';
        $trendyolOrders = [];
        return;
    }

    // API'ye "TR yerel = UTC" diliminde gün sınırları gönderilir; bitiş günü tam dahil olsun diye end-of-day kullanılır
    $apiRange = toTrendyolApiDateRange($_POST['tr_start_date'] ?? '', $_POST['tr_end_date'] ?? '');
    $apiStartDate = $apiRange['start'] ?? null;
    $apiEndDate = $apiRange['end'] ?? null;
    // Yerel filtre için İstanbul gün başı / gün sonu (liste ve tsNorm karşılaştırması)
    $startDate = toTrendyolTimestamp($_POST['tr_start_date'] ?? '');
    $endDate = toTrendyolTimestampEndOfDay($_POST['tr_end_date'] ?? '');
    $sizeRaw = trim((string) ($_POST['tr_size'] ?? ''));
    $pageRaw = trim((string) ($_POST['tr_page'] ?? ''));
    $fetchAll = ($_POST['tr_fetch_all'] ?? '') === '1';
    $splitDaily = ($_POST['tr_split_daily'] ?? '') === '1';
    $autoClearCache = ($_POST['tr_auto_clear_cache'] ?? '') === '1';
    $onlyUninvoiced = ($_POST['tr_only_uninvoiced'] ?? '') === '1';
    $useStream = $dateField === 'lastModifiedDate';
    if ($useStream) {
        // lastModified date windows belong to the cursor stream contract.
        $fetchAll = true;
        $splitDaily = false;
    }
    $size = $sizeRaw !== '' ? max(1, min(200, (int) $sizeRaw)) : null;
    // IMPORTANT: do NOT use "$page" here (it is the routing page key).
    $apiPage = $pageRaw !== '' ? max(0, min(49, (int) $pageRaw)) : null;
    // If user wants day-by-day, we must fetch all pages per day.
    if ($splitDaily) {
        $fetchAll = true;
    }
    if ($fetchAll) {
        $size = 200;
        // "Tüm sayfalar" daima ilk sayfadan başlamalı; kullanıcının
        // tek-sayfa alanı burada korunursa sonuç sessizce eksik kalır.
        $apiPage = 0;
    }
    $orderByField = ($_POST['tr_order_field'] ?? 'PackageLastModifiedDate') === 'PackageLastModifiedDate'
        ? 'PackageLastModifiedDate'
        : 'PackageLastModifiedDate';
    $statusParam = implode(',', trendyolNormalizePackageStatuses(
        $_POST['tr_status'] ?? [],
        $onlyUninvoiced
    ));
    $params = [
        'status' => trim((string) $statusParam),
        'orderNumber' => trim((string) ($_POST['tr_order_number'] ?? '')),
        'supplierId' => trim((string) ($_POST['tr_supplier_id'] ?? '')),
        'shipmentPackageIds' => trim((string) ($_POST['tr_package_ids'] ?? '')),
        'page' => $apiPage,
        'size' => $size,
        'orderByField' => $orderByField,
        'orderByDirection' => ($_POST['tr_order_dir'] ?? 'DESC') === 'ASC' ? 'ASC' : 'DESC',
        'startDate' => $apiStartDate,
        'endDate' => $apiEndDate,
    ];
    $error = null;

    if ($autoClearCache) {
        $clearErr = null;
        if (!clearTrendyolOrdersCache($dbConfig, $clearErr)) {
            $message = 'Cache temizlenemedi: ' . ($clearErr ?: 'Bilinmeyen hata');
            $messageType = 'error';
            $trendyolOrders = [];
            $_SESSION['trendyol_last_orders'] = [];
            // stop here to avoid mixing old/new data when user expects clean run
            return;
        }
        $_SESSION['trendyol_last_orders'] = [];
    }

    if ($fetchAll) {
        $allOrders = [];
        $currentPage = 0;
        $totalPages = 1;
        $scannedDays = 0;

        if ($useStream) {
            $streamResponse = automationFetchTrendyolOrderStream([
                'lastModifiedStartDate' => $startDate,
                'lastModifiedEndDate' => $endDate,
                'size' => 200,
            ], $config, $error, dbConfig: $dbConfig);
            if ($streamResponse) {
                $allOrders = trendyolFilterStreamPackages(
                    $streamResponse['content'] ?? [],
                    $params
                );
                if (($params['orderByDirection'] ?? 'DESC') === 'ASC') {
                    $allOrders = array_reverse($allOrders);
                }
                $currentPage = (int) ($streamResponse['streamRequests'] ?? 1);
            }
        } elseif ($splitDaily) {
            // Daily splitting narrows each classic 10,000-record result window.
            $startStr = normalizeTrendyolDateString($_POST['tr_start_date'] ?? '');
            $endStr = normalizeTrendyolDateString($_POST['tr_end_date'] ?? '');
            if ($startStr === '' || $endStr === '') {
                $error = 'Gün gün çekmek için başlangıç ve bitiş tarihi zorunlu.';
            } elseif (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $startStr) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $endStr)) {
                $error = 'Tarih formatı geçersiz. (YYYY-AA-GG veya GG.AA.YYYY kullanın)';
            } else {
                @set_time_limit(0);
                $tz = new DateTimeZone('Europe/Istanbul');
                $startDt = DateTimeImmutable::createFromFormat('Y-m-d', $startStr, $tz) ?: null;
                $endDt = DateTimeImmutable::createFromFormat('Y-m-d', $endStr, $tz) ?: null;
                if (!$startDt || !$endDt) {
                    $error = 'Tarih formatı geçersiz. (Y-m-d bekleniyor)';
                } elseif ($startDt > $endDt) {
                    $error = 'Başlangıç tarihi bitiş tarihinden büyük olamaz.';
                } else {
                    $days = (int) $startDt->diff($endDt)->days + 1;
                    // Classic shipment packages endpoint accepts at most 14 calendar days.
                    if ($days > 14) {
                        $error = 'Seçilen tarih aralığı çok uzun (' . $days . ' gün). Lütfen 14 günü geçmeyen bir aralık seçin.';
                    } else {
                        $rangeStart = $startDt->setTime(0, 0, 0);
                        $rangeEnd = $endDt->setTime(23, 59, 59);

                        $cursor = $rangeStart;
                        while ($cursor <= $rangeEnd) {
                            // Legacy endpoint uses Trendyol's documented GMT+3 wall-clock scalar.
                            $dayStr = $cursor->format('Y-m-d');
                            $dayRange = toTrendyolApiDateRange($dayStr, $dayStr);
                            $params['startDate'] = $dayRange['start'];
                            $params['endDate'] = $dayRange['end'];
                            $params['size'] = 200;
                            $currentPage = 0;
                            $totalPages = 1;

                            do {
                                $params['page'] = $currentPage;
                                $response = fetchTrendyolOrders($params, $config, $error, $dbConfig);
                                if (!$response) {
                                    break 2; // stop day loop
                                }
                                $content = $response['content'] ?? [];
                                $allOrders = array_merge($allOrders, $content);
                                $totalPages = (int) ($response['totalPages'] ?? 1);
                                if (trendyolClassicResultWindowReached($response)) {
                                    $error = 'Klasik Trendyol servisi 10.000 kayıtlık sorgu penceresine ulaştı; sonuç eksik olabilir. Tarih/statü aralığını daraltın. Periyodik tarama otomatik olarak stream servisini kullanır.';
                                    break 2;
                                }
                                $currentPage++;

                                // Central seller limiter spaces every request and coordinates cron/UI workers.
                            } while ($currentPage < $totalPages);

                            $scannedDays++;
                            $cursor = $cursor->modify('+1 day');
                        }
                    }
                }
            }
        } else {
            // Normal "fetch all pages" mode
            $currentPage = $apiPage ?? 0;
            $totalPages = 1;
            do {
                $params['page'] = $currentPage;
                $response = fetchTrendyolOrders($params, $config, $error, $dbConfig);
                if (!$response) {
                    break;
                }
                $content = $response['content'] ?? [];
                $allOrders = array_merge($allOrders, $content);
                $totalPages = (int) ($response['totalPages'] ?? 1);
                if (trendyolClassicResultWindowReached($response)) {
                    $error = 'Klasik Trendyol servisi 10.000 kayıtlık sorgu penceresine ulaştı; sonuç eksik olabilir. Tarih/statü aralığını daraltın. Periyodik tarama otomatik olarak stream servisini kullanır.';
                    break;
                }
                $currentPage++;
            } while ($currentPage < $totalPages);
        }

        if ($error) {
            $message = 'Trendyol hatası: ' . $error;
            $messageType = 'error';
        } else {
            // orderDate uses Trendyol's legacy GMT+3 scalar; lastModifiedDate is standard Unix ms.
            if ($startDate || $endDate) {
                $allOrders = array_values(array_filter($allOrders, static function ($o) use ($startDate, $endDate, $dateField) {
                    $ts = (int) ($dateField === 'orderDate' ? ($o['orderDate'] ?? 0) : ($o['lastModifiedDate'] ?? 0));
                    $tsNorm = trendyolNormalizeTimestampForFilter($ts, $dateField);
                    if ($startDate && $tsNorm < $startDate) return false;
                    if ($endDate && $tsNorm > $endDate) return false;
                    return true;
                }));
            }

            // De-duplicate packages (important when looping day-by-day)
            $dedup = [];
            foreach ($allOrders as $o) {
                $pid = (string) ($o['shipmentPackageId'] ?? '');
                if ($pid === '') continue;
                // last write wins (usually newest lastModifiedDate)
                $dedup[$pid] = $o;
            }
            $trendyolOrders = array_values($dedup);

            // If user wants "only uninvoiced", also exclude packages that we already uploaded invoice file for.
            if ($onlyUninvoiced) {
                $uplErr = null;
                $uploadedSet = loadTrendyolInvoiceUploadSet($dbConfig, $uplErr);
                if ($uplErr) {
                    $message = 'Trendyol paketleri alındı fakat fatura-yüklendi kontrolü yapılamadı: ' . $uplErr;
                    $messageType = 'error';
                    // Fail-safe: do not show potentially invoiced packages as uninvoiced
                    $trendyolOrders = [];
                    $_SESSION['trendyol_last_orders'] = [];
                    return;
                }
                $trendyolOrders = array_values(array_filter($trendyolOrders, static function ($o) use ($uploadedSet) {
                    $pid = (string) ($o['shipmentPackageId'] ?? '');
                    if ($pid === '') return false;
                    // 1) Local upload marker
                    if (isset($uploadedSet[$pid])) return false;
                    // 2) Trendyol JSON markers (invoiceLink, packageHistories Invoiced, status Invoiced)
                    return !trendyolOrderHasInvoiceMarker(is_array($o) ? $o : []);
                }));
            }

            // Count line rows for clarity (UI shows lines, not packages)
            $lineRows = 0;
            foreach ($trendyolOrders as $o) {
                $lineRows += is_array($o['lines'] ?? null) ? count($o['lines']) : 0;
            }
            $result = null;
            $resultTitle = '';
            $resultFormat = 'json';
            $_SESSION['trendyol_last_orders'] = $trendyolOrders;
            $saveError = null;
            if (!empty($trendyolOrders) && saveTrendyolOrders($dbConfig, $trendyolOrders, $saveError)) {
                $extra = $useStream
                    ? ' (Stream isteği: ' . $currentPage . ')'
                    : ($splitDaily ? ' (Gün tarandı: ' . $scannedDays . ')' : '');
                $message = 'Trendyol paketleri kaydedildi. Paket: ' . count($trendyolOrders) . ', Satır: ' . $lineRows . $extra;
                $messageType = 'success';
            } elseif (!empty($trendyolOrders)) {
                $message = 'Paketler alındı ancak DB kaydı başarısız. Hata: ' . $saveError;
                $messageType = 'error';
            } else {
                // Debug: Tüm sayfalar çekildi ama sonuç boş
                $message = $useStream
                    ? 'Trendyol sipariş paketi bulunamadı. (Stream isteği: ' . $currentPage . ')'
                    : ($splitDaily
                        ? 'Trendyol sipariş paketi bulunamadı. (Gün tarandı: ' . $scannedDays . ')'
                        : 'Trendyol sipariş paketi bulunamadı. (Toplam sayfa tarandı: ' . $currentPage . ')');
                $messageType = 'error';
            }
        }
    } else {
        $response = fetchTrendyolOrders($params, $config, $error, $dbConfig);
        if ($response) {
            $trendyolOrders = $response['content'] ?? [];
            if ($startDate || $endDate) {
                $trendyolOrders = array_values(array_filter($trendyolOrders, static function ($o) use ($startDate, $endDate, $dateField) {
                    $ts = (int) ($dateField === 'orderDate' ? ($o['orderDate'] ?? 0) : ($o['lastModifiedDate'] ?? 0));
                    $tsNorm = trendyolNormalizeTimestampForFilter($ts, $dateField);
                    if ($startDate && $tsNorm < $startDate) return false;
                    if ($endDate && $tsNorm > $endDate) return false;
                    return true;
                }));
            }

            // De-duplicate packages in single-call mode too
            $dedup = [];
            foreach ($trendyolOrders as $o) {
                $pid = (string) ($o['shipmentPackageId'] ?? '');
                if ($pid === '') continue;
                $dedup[$pid] = $o;
            }
            $trendyolOrders = array_values($dedup);

            // If user wants "only uninvoiced", also exclude packages that we already uploaded invoice file for.
            if ($onlyUninvoiced) {
                $uplErr = null;
                $uploadedSet = loadTrendyolInvoiceUploadSet($dbConfig, $uplErr);
                if ($uplErr) {
                    $message = 'Cache alındı fakat fatura-yüklendi kontrolü yapılamadı: ' . $uplErr;
                    $messageType = 'error';
                    $trendyolOrders = [];
                    $_SESSION['trendyol_last_orders'] = [];
                    return;
                }
                $trendyolOrders = array_values(array_filter($trendyolOrders, static function ($o) use ($uploadedSet) {
                    $pid = (string) ($o['shipmentPackageId'] ?? '');
                    if ($pid === '') return false;
                    if (isset($uploadedSet[$pid])) return false;
                    return !trendyolOrderHasInvoiceMarker(is_array($o) ? $o : []);
                }));
            }
            $lineRows = 0;
            foreach ($trendyolOrders as $o) {
                $lineRows += is_array($o['lines'] ?? null) ? count($o['lines']) : 0;
            }
            $result = null;
            $resultTitle = '';
            $resultFormat = 'json';
            $_SESSION['trendyol_last_orders'] = $trendyolOrders;
            $saveError = null;
            if (!empty($trendyolOrders) && saveTrendyolOrders($dbConfig, $trendyolOrders, $saveError)) {
                $message = 'Trendyol paketleri kaydedildi. Paket: ' . count($trendyolOrders) . ', Satır: ' . $lineRows;
                $messageType = 'success';
            } elseif (!empty($trendyolOrders)) {
                $message = 'Paketler alındı ancak DB kaydı başarısız. Hata: ' . $saveError;
                $messageType = 'error';
            } else {
                // Debug: API yanıtı geldi ama content boş
                $debugInfo = 'totalElements: ' . ($response['totalElements'] ?? 'N/A') . 
                            ', totalPages: ' . ($response['totalPages'] ?? 'N/A') . 
                            ', page: ' . ($response['page'] ?? 'N/A');
                $message = 'Trendyol sipariş paketi bulunamadı. (API Yanıt: ' . $debugInfo . ')';
                $messageType = 'error';
            }
        } else {
            $message = 'Trendyol API hatası: ' . $error;
            $messageType = 'error';
        }
    }
}

// Trendyol cache temizle (sipariş paketleri tablosu)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'trendyol_clear_cache') {
    try {
        @set_time_limit(0);
        @ini_set('max_execution_time', '0');

        $clearErr = null;
        if (!clearTrendyolOrdersCache($dbConfig, $clearErr)) {
            throw new RuntimeException('Cache temizlenemedi: ' . ($clearErr ?: 'Bilinmeyen hata'));
        }
        $_SESSION['trendyol_last_orders'] = [];
        $message = 'Trendyol cache temizlendi.';
        $messageType = 'success';
    } catch (Exception $e) {
        $message = 'Cache temizleme hatası: ' . $e->getMessage();
        $messageType = 'error';
    }
}

// Trendyol cache'den getir
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'trendyol_load_cache') {
    $statusParam = $_POST['tr_status'] ?? [];
    $onlyUninvoiced = ($_POST['tr_only_uninvoiced'] ?? '') === '1';
    $startDate = toTrendyolTimestamp($_POST['tr_start_date'] ?? '');
    $endDate = toTrendyolTimestampEndOfDay($_POST['tr_end_date'] ?? '');
    $dateField = ($_POST['tr_date_field'] ?? 'lastModifiedDate') === 'orderDate' ? 'orderDate' : 'lastModifiedDate';
    $statusParam = trendyolNormalizePackageStatuses($statusParam, $onlyUninvoiced);
    $filters = [
        'status' => $statusParam,
        'orderNumber' => trim((string) ($_POST['tr_order_number'] ?? '')),
        'shipmentPackageId' => trim((string) ($_POST['tr_package_ids'] ?? '')),
        'startDate' => $startDate,
        'endDate' => $endDate,
        'dateField' => $dateField,
    ];
    $limitRaw = trim((string) ($_POST['tr_cache_limit'] ?? '200'));
    $limit = $limitRaw !== '' ? (int) $limitRaw : 200;
    $loadError = null;
    $trendyolOrders = loadTrendyolCachedOrders($dbConfig, $filters, $limit, $loadError);
    if ($loadError) {
        $message = 'Cache okunamadı: ' . $loadError;
        $messageType = 'error';
    } elseif (!empty($trendyolOrders)) {
        // If user wants "only uninvoiced", also exclude packages that we already uploaded invoice file for.
        if ($onlyUninvoiced) {
            $uplErr = null;
            $uploadedSet = loadTrendyolInvoiceUploadSet($dbConfig, $uplErr);
            if ($uplErr) {
                $message = 'Cache okundu fakat fatura-yüklendi kontrolü yapılamadı: ' . $uplErr;
                $messageType = 'error';
                $trendyolOrders = [];
                $_SESSION['trendyol_last_orders'] = [];
                return;
            }
            $trendyolOrders = array_values(array_filter($trendyolOrders, static function ($o) use ($uploadedSet) {
                $pid = (string) ($o['shipmentPackageId'] ?? '');
                if ($pid === '') return false;
                if (isset($uploadedSet[$pid])) return false;
                return !trendyolOrderHasInvoiceMarker(is_array($o) ? $o : []);
            }));
        }
        $result = null;
        $resultTitle = '';
        $resultFormat = 'json';
        $_SESSION['trendyol_last_orders'] = $trendyolOrders;
        $message = 'Cache’den paketler getirildi. Adet: ' . count($trendyolOrders);
        $messageType = 'success';
    } else {
        $message = 'Cache’de eşleşen paket bulunamadı.';
        $messageType = 'error';
    }
}

// Trendyol siparişlerinden fatura oluşturma (paket bazlı: aynı shipmentPackageId tek faturada)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'trendyol_invoice') {
    try {
        // Creating many drafts can take long; avoid 120s timeout.
        @set_time_limit(0);
        @ini_set('max_execution_time', '0');

        if (!$gibInvoice) {
            throw new RuntimeException('GİB bağlantısı kurulamadı.');
        }
        $orders = $_SESSION['trendyol_last_orders'] ?? [];
        if (empty($orders) || !is_array($orders)) {
            throw new RuntimeException('Trendyol sipariş listesi bulunamadı. Önce paketleri çekiniz.');
        }
        $mode = $_POST['tr_invoice_mode'] ?? 'selected';
        $selectedIds = $_POST['tr_invoice_ids'] ?? [];
        if (!is_array($selectedIds)) {
            $selectedIds = [];
        }
        $selectedIds = array_values(array_unique(array_map('strval', $selectedIds)));

        // Fatura tarihi: mevcut sipariş tarihi veya kullanıcının seçtiği tarih (saatler sipariş saatinde kalır)
        $overrideTarih = null;
        $dateMode = trim((string) ($_POST['tr_invoice_date_mode'] ?? 'original'));
        if ($dateMode === 'custom') {
            $customDate = trim((string) ($_POST['tr_invoice_custom_date'] ?? ''));
            if ($customDate !== '') {
                $tz = new DateTimeZone('Europe/Istanbul');
                $dt = DateTimeImmutable::createFromFormat('Y-m-d', $customDate, $tz);
                if ($dt) {
                    $overrideTarih = $dt->format('d/m/Y');
                }
            }
        }

        $created = [];
        $failed = [];

        // IMPORTANT:
        // Draft (SMS onaysız) PDF'ler "IMZASIZ" olur. Bu yüzden PDF indirmeyi burada otomatik yapmıyoruz.
        // Bunun yerine UUID + paketNo eşleşmesini DB'ye kaydediyoruz; kullanıcı imza/onay sonrası toplu indirebilir.
        $queueSaveError = null;
        
        foreach ($orders as $order) {
            if (!is_array($order)) {
                $failed[] = ['error' => 'Trendyol siparis kaydi gecersiz; taslak olusturulmadi.'];
                continue;
            }
            $packageId = (string) ($order['shipmentPackageId'] ?? '');
            if ($packageId === '' || !ctype_digit($packageId) || (int) $packageId <= 0) {
                $failed[] = ['error' => 'Trendyol shipmentPackageId gecersiz; taslak olusturulmadi.'];
                continue;
            }
            if ($mode === 'selected' && !in_array($packageId, $selectedIds, true)) {
                continue;
            }

            $packageStatus = (string) ($order['shipmentPackageStatus'] ?? $order['status'] ?? '');
            if (trendyolIsAwaitingStatus($packageStatus)) {
                $failed[] = [
                    'shipmentPackageId' => $packageId,
                    'orderNumber' => $order['orderNumber'] ?? null,
                    'lineCount' => is_array($order['lines'] ?? null) ? count($order['lines']) : null,
                    'error' => 'Awaiting paketi ödeme kontrolündedir; Trendyol bu statüde işlem yapılmamasını ister.',
                ];
                continue;
            }

            // Prevent re-creating invoices for the same package
            $existingErr = null;
            $existing = getGibTrendyolQueueByPackageId($dbConfig, (int) $packageId, $existingErr);
            if ($existingErr) {
                // If we can't check, be safe and block (avoid duplicates)
                $failed[] = [
                    'shipmentPackageId' => $packageId,
                    'orderNumber' => $order['orderNumber'] ?? null,
                    'lineCount' => is_array($order['lines'] ?? null) ? count($order['lines']) : null,
                    'error' => 'Kontrol hatası (kuyruk okunamadı): ' . $existingErr,
                ];
                continue;
            }
            if ($existing && !empty($existing['uuid'])) {
                $failed[] = [
                    'shipmentPackageId' => $packageId,
                    'orderNumber' => $order['orderNumber'] ?? null,
                    'lineCount' => is_array($order['lines'] ?? null) ? count($order['lines']) : null,
                    'error' => 'Bu paket için zaten fatura oluşturulmuş. UUID: ' . (string) $existing['uuid']
                        . ((int) ($existing['signed'] ?? 0) === 1 ? ' (İmzalı)' : ' (Taslak)'),
                ];
                continue;
            }

            // Extra safety: if Trendyol already marks this package as invoiced, don't create again.
            if (trendyolOrderHasInvoiceMarker(is_array($order) ? $order : [])) {
                $failed[] = [
                    'shipmentPackageId' => $packageId,
                    'orderNumber' => $order['orderNumber'] ?? null,
                    'lineCount' => is_array($order['lines'] ?? null) ? count($order['lines']) : null,
                    'error' => 'Trendyol bu paketi faturalı gösteriyor (invoiceLink / packageHistories:Invoiced). Yeniden fatura oluşturulmadı.',
                ];
                continue;
            }

            // This panel creates e-Archive drafts only. By explicit business
            // policy corporate Trendyol orders use e-Archive regardless of the
            // e-Invoice marker; individual e-Invoice recipients remain blocked.
            $invoiceRoute = manualTrendyolInvoiceRoute(is_array($order) ? $order : []);
            if ($invoiceRoute['route'] !== 'e_archive') {
                $failed[] = [
                    'shipmentPackageId' => $packageId,
                    'orderNumber' => $order['orderNumber'] ?? null,
                    'lineCount' => is_array($order['lines'] ?? null) ? count($order['lines']) : null,
                    'error' => ($invoiceRoute['route'] === 'e_invoice'
                        ? 'Alici e-Fatura kayitli; e-Arsiv taslagi olusturulmadi. '
                        : 'Belge tipi manuel incelenmeli; e-Arsiv taslagi olusturulmadi. ')
                        . $invoiceRoute['reason'],
                ];
                continue;
            }

            // Yurtdışı sipariş güvenlik kontrolü: e-Arşiv yalnızca yurtiçi satışlar için.
            // Form/checkbox bypass'larına karşı backend tarafında da bloke.
            $invAddrCheck = is_array($order['invoiceAddress'] ?? null) ? $order['invoiceAddress'] : [];
            $shipAddrCheck = is_array($order['shipmentAddress'] ?? null) ? $order['shipmentAddress'] : [];
            $invCountryCheck = strtoupper(trim((string) ($invAddrCheck['countryCode'] ?? '')));
            $shipCountryCheck = strtoupper(trim((string) ($shipAddrCheck['countryCode'] ?? '')));
            $currencyCheck = strtoupper(trim((string) ($order['currencyCode'] ?? '')));
            if ($invCountryCheck !== 'TR' || $shipCountryCheck !== 'TR' || $currencyCheck !== 'TRY') {
                $failed[] = [
                    'shipmentPackageId' => $packageId,
                    'orderNumber' => $order['orderNumber'] ?? null,
                    'lineCount' => is_array($order['lines'] ?? null) ? count($order['lines']) : null,
                    'error' => 'Ülke/para birimi güvenlik kontrolü başarısız '
                        . '(fatura ülkesi: ' . ($invCountryCheck ?: 'eksik')
                        . ', teslim: ' . ($shipCountryCheck ?: 'eksik')
                        . ', para birimi: ' . ($currencyCheck ?: 'eksik')
                        . '). e-Arşiv kesilmedi; e-İhracat süreci farklıdır.',
                ];
                continue;
            }

            $lines = $order['lines'] ?? [];
            if (empty($lines) || !is_array($lines)) {
                // If no line data, skip (can't build invoice items)
                $failed[] = [
                    'shipmentPackageId' => $packageId,
                    'orderNumber' => $order['orderNumber'] ?? null,
                    'lineCount' => 0,
                ];
                continue;
            }

            [$orderTarih, $saat] = trendyolDateParts((int) ($order['orderDate'] ?? 0));
            $tarih = $overrideTarih !== null ? $overrideTarih : $orderTarih;
            $orderReference = trendyolGibOrderReferenceFields($order);
            // Custom modda sadece tarih değişir; saat her zaman sipariş saatinde kalır
            $invoiceAddress = $invAddrCheck;
            $countryCode = $invoiceAddress['countryCode'] ?? 'TR';
            $invoice = [
                'tarih' => $tarih,
                'saat' => $saat,
                'siparisNumarasi' => $orderReference['siparisNumarasi'],
                'siparisTarihi' => $orderReference['siparisTarihi'],
                'vknTckn' => automationTrendyolRecipientIdentity($order),
                'vergiDairesi' => (string) ($invoiceAddress['taxOffice'] ?? ''),
                'aliciUnvan' => (string) ($invoiceAddress['company'] ?? ''),
                'aliciAdi' => (string) ($invoiceAddress['firstName'] ?? $order['customerFirstName'] ?? ''),
                'aliciSoyadi' => (string) ($invoiceAddress['lastName'] ?? $order['customerLastName'] ?? ''),
                'adres' => (string) ($invoiceAddress['fullAddress'] ?? $invoiceAddress['address1'] ?? ''),
                'mahalleSemtIlce' => (string) ($invoiceAddress['neighborhood'] ?? $invoiceAddress['district'] ?? ''),
                'sehir' => (string) ($invoiceAddress['city'] ?? ''),
                'ulke' => $countryCode === 'TR' ? 'Türkiye' : (string) $countryCode,
            ];

            try {
                $malHizmetListe = [];
                foreach ($lines as $line) {
                    if (!is_array($line)) {
                        continue;
                    }
                    $malHizmetListe[] = automationBuildInvoiceLine($line);
                }
                if ($malHizmetListe === []) {
                    throw new RuntimeException('Faturaya aktarilabilir urun satiri yok.');
                }
                $invoice['malHizmetListe'] = $malHizmetListe;

                if (!automationIsValidVknTckn($invoice['vknTckn'] ?? '')) {
                    throw new DraftPreflightException(
                        'Musteri VKN/TCKN bilgisi eksik veya gecersiz; GIB taslak istegi gonderilmedi.'
                    );
                }

                $model = InvoiceModel::new($invoice);
                $trendyolTotal = automationTrendyolOrderTotal($order);
                $invoiceTotal = $model->getPaymentTotal();
            } catch (Throwable $e) {
                $failed[] = [
                    'shipmentPackageId' => $packageId,
                    'orderNumber' => $order['orderNumber'] ?? null,
                    'lineCount' => count($lines),
                    'error' => 'Fatura satir/model dogrulamasi basarisiz; taslak olusturulmadi: ' . $e->getMessage(),
                ];
                continue;
            }
            if (!manualInvoiceAmountsMatch($trendyolTotal, $invoiceTotal, 0.02)) {
                $failed[] = [
                    'shipmentPackageId' => $packageId,
                    'orderNumber' => $order['orderNumber'] ?? null,
                    'lineCount' => count($lines),
                    'error' => sprintf(
                        'Tutar mutabakati basarisiz: Trendyol %.2f TL, GIB taslagi %.2f TL (tolerans 0,02 TL). Taslak olusturulmadi.',
                        $trendyolTotal,
                        $invoiceTotal
                    ),
                ];
                continue;
            }

            $claimError = null;
            $claimToken = beginGibTrendyolInvoiceClaim($dbConfig, (int) $packageId, $claimError);
            if ($claimToken === null) {
                $failed[] = [
                    'shipmentPackageId' => $packageId,
                    'orderNumber' => $order['orderNumber'] ?? null,
                    'lineCount' => count($lines),
                    'error' => 'Paket atomik olarak ayrilamadi; yeni GIB istegi gonderilmedi. '
                        . 'Mevcut veya sonucu belirsiz taslak kaydi manuel uzlastirilmali: '
                        . ($claimError ?? 'bilinmeyen hata'),
                ];
                continue;
            }

            $createdUuid = '';
            $gibCallStarted = false;
            try {
                $gibCallStarted = true;
                if (!$gibInvoice->createDraft($model)) {
                    throw new RuntimeException('GIB createDraft false dondurdu.');
                }
                $createdUuid = trim((string) $model->getUuid());
                if ($createdUuid === '') {
                    throw new DraftCorrelationException('GIB taslagi olustu ancak sunucu UUIDsi alinamadi.');
                }

                $queueSaveError = null;
                $queueSaved = upsertGibTrendyolInvoiceQueue($dbConfig, [
                    'uuid' => $createdUuid,
                    'shipment_package_id' => (int) $packageId,
                    'order_number' => (string) ($order['orderNumber'] ?? ''),
                    'line_count' => count($lines),
                    'created_at' => (new DateTimeImmutable())->format('Y-m-d H:i:s'),
                    'downloaded_at' => null,
                    'pdf_path' => null,
                    'signed' => 0,
                    'last_error' => null,
                ], $queueSaveError);
                if (!$queueSaved) {
                    throw new RuntimeException(
                        'GIB taslagi olustu fakat UUID kuyruga yazilamadi: ' . ($queueSaveError ?? 'bilinmeyen DB hatasi')
                    );
                }

                $verifyError = null;
                $savedQueue = getGibTrendyolQueueByPackageId($dbConfig, (int) $packageId, $verifyError);
                if ($verifyError !== null || !is_array($savedQueue)
                    || !hash_equals($createdUuid, (string) ($savedQueue['uuid'] ?? ''))) {
                    throw new RuntimeException(
                        'GIB taslagi olustu fakat paket-UUID kuyruk eslesmesi dogrulanamadi'
                        . ($verifyError ? ': ' . $verifyError : '.')
                    );
                }

                $completeError = null;
                $claimCompleted = completeGibTrendyolInvoiceClaim(
                    $dbConfig, (int) $packageId, $claimToken, $createdUuid, $completeError
                );
                if (!$claimCompleted) {
                    throw new RuntimeException(
                        'GIB taslagi ve kuyruk kaydi olustu fakat atomik claim tamamlanamadi: '
                        . ($completeError ?? 'bilinmeyen DB hatasi')
                    );
                }
                $created[] = [
                    'shipmentPackageId' => $packageId,
                    'orderNumber' => $order['orderNumber'] ?? null,
                    'lineCount' => count($lines),
                    'uuid' => $createdUuid,
                    'pdfPath' => null,
                    'pdfError' => null,
                ];
            } catch (DraftCorrelationException|DraftRejectedException|BadResponseException $e) {
                $markError = null;
                markGibTrendyolInvoiceClaimUncertain(
                    $dbConfig, (int) $packageId, $claimToken,
                    $createdUuid !== '' ? $createdUuid : null, $e->getMessage(), $markError
                );
                $failed[] = [
                    'shipmentPackageId' => $packageId,
                    'orderNumber' => $order['orderNumber'] ?? null,
                    'lineCount' => count($lines),
                    'uuid' => $createdUuid ?: null,
                    'error' => 'GIB sonucu belirsiz; otomatik yeniden kesim kilitlendi: ' . $e->getMessage(),
                ];
            } catch (DraftPreflightException $e) {
                // Only preflight proves the mutating request was never sent.
                $releaseError = null;
                $released = releaseGibTrendyolInvoiceClaim(
                    $dbConfig, (int) $packageId, $claimToken, $releaseError
                );
                $failed[] = [
                    'shipmentPackageId' => $packageId,
                    'orderNumber' => $order['orderNumber'] ?? null,
                    'lineCount' => count($lines),
                    'error' => $e->getMessage()
                        . (!$released ? ' Claim serbest birakilamadi; yeniden deneme kilitli: '
                            . ($releaseError ?? 'bilinmeyen DB hatasi') : ''),
                ];
            } catch (FaturaException $e) {
                // Any other SDK/API failure after entering createDraft may have
                // happened after the portal side effect. Keep the claim.
                $markError = null;
                markGibTrendyolInvoiceClaimUncertain(
                    $dbConfig, (int) $packageId, $claimToken,
                    $createdUuid !== '' ? $createdUuid : null, $e->getMessage(), $markError
                );
                $failed[] = [
                    'shipmentPackageId' => $packageId,
                    'orderNumber' => $order['orderNumber'] ?? null,
                    'lineCount' => count($lines),
                    'uuid' => $createdUuid ?: null,
                    'error' => 'GIB sonucu belirsiz; otomatik yeniden kesim kilitlendi: ' . $e->getMessage(),
                ];
            } catch (Throwable $e) {
                if ($gibCallStarted) {
                    $markError = null;
                    markGibTrendyolInvoiceClaimUncertain(
                        $dbConfig, (int) $packageId, $claimToken,
                        $createdUuid !== '' ? $createdUuid : null, $e->getMessage(), $markError
                    );
                } else {
                    $releaseError = null;
                    releaseGibTrendyolInvoiceClaim($dbConfig, (int) $packageId, $claimToken, $releaseError);
                }
                $failed[] = [
                    'shipmentPackageId' => $packageId,
                    'orderNumber' => $order['orderNumber'] ?? null,
                    'lineCount' => count($lines),
                    'uuid' => $createdUuid ?: null,
                    'error' => ($createdUuid !== '' ? 'Taslak olustu; yeniden kesim kilitlendi: ' : '') . $e->getMessage(),
                ];
            }
        }

        if (!empty($created) || !empty($failed)) {
            setResult($result, $resultTitle, $resultFormat, [
                'created' => $created,
                'failed' => $failed,
            ], 'Trendyol Fatura Sonucu');
            $totalLines = array_sum(array_column($created, 'lineCount'));
            $message = 'Fatura oluşturma tamamlandı. Paket: ' . count($created) . ', Satır: ' . $totalLines . ', Hatalı: ' . count($failed);
            if (!empty($created)) {
                $message .= ' Aşağıdaki “Sıradaki adım” kutusundan SMS imzasına geçebilirsiniz.';
                $_SESSION['manual_draft_next'] = [
                    'uuids' => array_values(array_filter(array_map(static fn ($r) => (string) ($r['uuid'] ?? ''), $created))),
                    'packages' => array_values(array_filter(array_map(static fn ($r) => (string) ($r['shipmentPackageId'] ?? ''), $created))),
                    'failed' => count($failed),
                ];
            }
            $messageType = empty($failed) ? 'success' : 'error';
        } else {
            $message = 'Fatura oluşturulmadı. Lütfen paket seçimi yapın veya tümünü seçin.';
            $messageType = 'error';
        }
    } catch (Exception $e) {
        $message = 'Fatura oluşturma hatası: ' . $e->getMessage();
        $messageType = 'error';
    }
}

// GİB - Trendyol PDF kuyruğu: imza sonrası toplu indir
// Bind an already-created, read-only verified GIB draft to a UUID-less
// uncertain Trendyol package claim. This flow never calls createDraft/deleteDraft.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'trendyol_reconcile_draft') {
    $reconcileLockPdo = null;
    $reconcileLockHeld = false;
    try {
        if (!$gibInvoice) {
            throw new RuntimeException('GIB baglantisi kurulamadi. Uzak taslaga veya yerel kayda dokunulmadi.');
        }
        $packageText = trim((string) ($_POST['reconcile_package_id'] ?? ''));
        $uuid = strtolower(trim((string) ($_POST['reconcile_uuid'] ?? '')));
        $dateText = trim((string) ($_POST['reconcile_invoice_date'] ?? ''));
        $confirmed = ($_POST['reconcile_confirm'] ?? '') === '1';
        if (!$confirmed) {
            throw new RuntimeException('Uzlastirma onayi verilmedi.');
        }
        if ($packageText === '' || !ctype_digit($packageText) || (int) $packageText <= 0) {
            throw new RuntimeException('Gecersiz shipmentPackageId.');
        }
        $packageId = (int) $packageText;
        if ($uuid !== '' && !\Ramsey\Uuid\Uuid::isValid($uuid)) {
            throw new RuntimeException('Gecersiz GIB ETTN/UUID degeri.');
        }
        $tz = new DateTimeZone('Europe/Istanbul');
        $invoiceDate = null;
        if ($dateText !== '') {
            $invoiceDate = DateTimeImmutable::createFromFormat('!Y-m-d', $dateText, $tz);
            $dateErrors = DateTimeImmutable::getLastErrors();
            if (!$invoiceDate || $invoiceDate->format('Y-m-d') !== $dateText
                || (is_array($dateErrors) && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0))) {
                throw new RuntimeException('GIB taslaginin fatura tarihi gecersiz.');
            }
            if ($invoiceDate > new DateTimeImmutable('today', $tz)) {
                throw new RuntimeException('Gelecek tarihli GIB taslagi uzlastirilamaz.');
            }
        }

        require_once __DIR__ . '/automation/db.php';
        require_once __DIR__ . '/automation/state_machine.php';
        $lockError = null;
        $reconcileLockPdo = getTrendyolPdo($dbConfig, $lockError);
        if (!$reconcileLockPdo) {
            throw new RuntimeException('Yerel uzlastirma DB baglantisi kurulamadi: ' . ($lockError ?? '?'));
        }
        automationEnsureSchema($reconcileLockPdo);
        if (!automationAcquireLock($reconcileLockPdo, 15)) {
            throw new RuntimeException('Otomasyon halen islem yurutuyor; uzlastirma yapilmadi.');
        }
        $reconcileLockHeld = true;

        $autoOrder = automationFindOrderByPackageId($reconcileLockPdo, $packageId);
        if (is_array($autoOrder)
            && (string) ($autoOrder['state'] ?? '') === 'creation_unknown'
            && trim((string) ($autoOrder['invoice_uuid'] ?? '')) === '') {
            $inspection = automationReconcileUnknownOrder(
                $reconcileLockPdo,
                $dbConfig,
                $config,
                (int) $autoOrder['id'],
                $uuid !== '' ? $uuid : null,
                true
            );
            setResult($result, $resultTitle, $resultFormat, $inspection, 'Otomasyon GIB Taslak Uzlastirma');
            $message = 'GIB taslagi otomasyon siparisiyle uzlastirildi. UUID: ' . $inspection['uuid'];
            $messageType = 'success';
        } else {

        $claimStmt = $reconcileLockPdo->prepare('SELECT claim_token, status, uuid
            FROM gib_trendyol_invoice_claims WHERE shipment_package_id = ? LIMIT 1');
        $claimStmt->execute([$packageId]);
        $claim = $claimStmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($claim)) {
            throw new RuntimeException('Bu paket icin uzlastirilabilir GIB claim kaydi bulunamadi.');
        }
        $claimStatus = (string) ($claim['status'] ?? '');
        $claimUuid = strtolower(trim((string) ($claim['uuid'] ?? '')));
        if ($claimStatus === 'completed' && $claimUuid !== '' && hash_equals($claimUuid, $uuid)) {
            $queueError = null;
            $existingQueue = getGibTrendyolQueueByPackageId($dbConfig, $packageId, $queueError);
            if ($queueError !== null || !is_array($existingQueue)
                || !hash_equals($uuid, strtolower((string) ($existingQueue['uuid'] ?? '')))) {
                throw new RuntimeException('Tamamlanmis claim ile UUID kuyruk kaniti uyusmuyor.');
            }
            $message = 'Bu GIB taslagi paketle daha once guvenle uzlastirilmis. UUID: ' . $uuid;
            $messageType = 'success';
        } else {
            if ($claimStatus !== 'uncertain' || $claimUuid !== '') {
                throw new RuntimeException('Paket claim durumu mevcut GIB taslagini baglamaya uygun degil.');
            }
            $claimToken = strtolower(trim((string) ($claim['claim_token'] ?? '')));

            $cacheError = null;
            $cachedOrders = loadTrendyolCachedOrders($dbConfig, [
                'shipmentPackageId' => $packageId,
            ], 2, $cacheError);
            if ($cacheError !== null) {
                throw new RuntimeException('Trendyol paket kaniti okunamadi: ' . $cacheError);
            }
            if (count($cachedOrders) !== 1 || !is_array($cachedOrders[0])) {
                throw new RuntimeException('Trendyol cache icinde paket tekil olarak bulunamadi; uzlastirma yapilmadi.');
            }
            $order = $cachedOrders[0];
            if ((int) ($order['shipmentPackageId'] ?? 0) !== $packageId) {
                throw new RuntimeException('Trendyol cache paket kimligi uyusmuyor.');
            }
            $route = manualTrendyolInvoiceRoute($order);
            if ($route['route'] !== 'e_archive') {
                throw new RuntimeException('Paket e-Arsiv uzlastirmasina uygun degil: ' . $route['reason']);
            }
            $invoiceAddress = is_array($order['invoiceAddress'] ?? null) ? $order['invoiceAddress'] : [];
            $shipmentAddress = is_array($order['shipmentAddress'] ?? null) ? $order['shipmentAddress'] : [];
            if (strtoupper(trim((string) ($invoiceAddress['countryCode'] ?? ''))) !== 'TR'
                || strtoupper(trim((string) ($shipmentAddress['countryCode'] ?? ''))) !== 'TR'
                || strtoupper(trim((string) ($order['currencyCode'] ?? ''))) !== 'TRY') {
                throw new RuntimeException('Paket ulke/para birimi e-Arsiv uzlastirmasina uygun degil.');
            }
            $recipientIdentity = automationTrendyolRecipientIdentity($order);
            if (!automationIsValidVknTckn($recipientIdentity)) {
                throw new RuntimeException('Trendyol paketindeki alici VKN/TCKN bilgisi eksik veya gecersiz.');
            }
            $orderNumber = trim((string) ($order['orderNumber'] ?? ''));
            if ($orderNumber === '') {
                throw new RuntimeException('Trendyol siparis numarasi eksik.');
            }
            $lines = is_array($order['lines'] ?? null) ? $order['lines'] : [];
            $invoiceLines = [];
            foreach ($lines as $line) {
                if (is_array($line)) $invoiceLines[] = automationBuildInvoiceLine($line);
            }
            if ($invoiceLines === []) {
                throw new RuntimeException('Trendyol paketinde uzlastirilabilir urun satiri yok.');
            }
            [, $orderTime] = trendyolDateParts((int) ($order['orderDate'] ?? 0));
            if ($invoiceDate === null) {
                [$orderTarih] = trendyolDateParts((int) ($order['orderDate'] ?? 0));
                $invoiceDate = DateTimeImmutable::createFromFormat('!d/m/Y', $orderTarih, $tz);
                if (!$invoiceDate) {
                    throw new RuntimeException('Siparis tarihinden GIB fatura tarihi cikarilamadi; tarihi girin veya UUID verin.');
                }
            }
            $model = InvoiceModel::new([
                'tarih' => $invoiceDate->format('d/m/Y'),
                'saat' => $orderTime,
                'siparisNumarasi' => $orderNumber,
                'vknTckn' => $recipientIdentity,
                'malHizmetListe' => $invoiceLines,
            ]);
            $trendyolTotal = automationTrendyolOrderTotal($order);
            if (!manualInvoiceAmountsMatch($trendyolTotal, $model->getPaymentTotal(), 0.02)) {
                throw new RuntimeException('Trendyol ve yeniden kurulan fatura tutari uzlasmiyor.');
            }

            // Read-only remote proof: exact date, recipient, total and order number,
            // with the same summary/status observed twice.
            $inspection = $uuid !== ''
                ? $gibInvoice->inspectInvoiceDraftForPayload($uuid, $model, true)
                : $gibInvoice->findInvoiceDraftForPayload($model, false);
            $bindError = null;
            if (!reconcileGibTrendyolInvoiceClaimWithPdo(
                $reconcileLockPdo,
                $packageId,
                $claimToken,
                (string) $inspection['uuid'],
                $orderNumber,
                count($invoiceLines),
                (bool) $inspection['signed'],
                $bindError
            )) {
                throw new RuntimeException('Yerel paket-UUID uzlastirmasi basarisiz: ' . ($bindError ?? '?'));
            }

            setResult($result, $resultTitle, $resultFormat, [
                'shipmentPackageId' => $packageId,
                'orderNumber' => $orderNumber,
                'uuid' => (string) $inspection['uuid'],
                'status' => (string) $inspection['status'],
                'matchStrength' => (string) $inspection['matchStrength'],
                'remoteMutation' => false,
            ], 'GIB Taslak Uzlastirma Sonucu');
            $message = 'GIB taslagi yeniden fatura kesilmeden paketle uzlastirildi. UUID: '
                . (string) $inspection['uuid'];
            $messageType = 'success';
        }
        }
    } catch (Throwable $e) {
        $message = 'GIB taslak uzlastirma hatasi: ' . $e->getMessage();
        $messageType = 'error';
    } finally {
        if ($reconcileLockHeld && $reconcileLockPdo instanceof PDO) {
            automationReleaseLock($reconcileLockPdo);
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'gib_bulk_download_trendyol_pdfs') {
    try {
        // Bulk PDF downloads/conversions can take long; avoid 120s timeout.
        @set_time_limit(0);
        @ini_set('max_execution_time', '0');

        if (!$gibInvoice) {
            throw new RuntimeException('GİB bağlantısı kurulamadı.');
        }
        $onlyPending = ($_POST['bulk_only_pending'] ?? '1') === '1';
        $signed = ($_POST['bulk_signed'] ?? '1') === '1'; // default: signed
        $limitRaw = (int) ($_POST['bulk_limit'] ?? 200);
        $limit = max(1, min(2000, $limitRaw));
        $pdfDir = trim((string) ($_POST['bulk_pdf_dir'] ?? ''));
        if ($pdfDir === '') {
            $pdfDir = __DIR__ . '/../downloads/gib_pdfs';
        }
        if (!is_dir($pdfDir) && !@mkdir($pdfDir, 0775, true) && !is_dir($pdfDir)) {
            throw new RuntimeException('PDF dizini oluşturulamadı: ' . $pdfDir);
        }

        $qErr = null;
        $rows = listGibTrendyolInvoiceQueue($dbConfig, [
            'only_pending' => $onlyPending,
        ], $limit, $qErr);
        if ($qErr) {
            throw new RuntimeException('Kuyruk okunamadı: ' . $qErr);
        }
        if (empty($rows)) {
            throw new RuntimeException('Kuyrukta indirilecek kayıt bulunamadı.');
        }

        $ok = [];
        $fail = [];
        foreach ($rows as $r) {
            $uuid = (string) ($r['uuid'] ?? '');
            if ($uuid === '') continue;
            $pkgId = (string) ($r['shipment_package_id'] ?? '');
            $baseName = $pkgId !== '' ? $pkgId : $uuid;

            $zipPath = rtrim($pdfDir, "\\/") . DIRECTORY_SEPARATOR . $baseName . '.zip';
            $pdfPath = rtrim($pdfDir, "\\/") . DIRECTORY_SEPARATOR . $baseName . '.pdf';

            $err = null;
            $pdfSaved = null;
            // Idempotent: PDF zaten varsa indirme atla (manuel akış için race koruma)
            if (is_file($pdfPath) && filesize($pdfPath) >= 1024) {
                $pdfSaved = $pdfPath;
            } elseif (downloadGibDocumentZip($gibInvoice, $uuid, $signed, $zipPath, $err)) {
                if (extractPdfFromZip($zipPath, $pdfPath, $err)) {
                    $pdfSaved = $pdfPath;
                }
                @unlink($zipPath);
            }

            if ($pdfSaved) {
                markGibTrendyolQueueResult($dbConfig, $uuid, $pdfSaved, $signed, null, $err);
                $ok[] = [
                    'uuid' => $uuid,
                    'shipmentPackageId' => $pkgId ?: null,
                    'pdfPath' => $pdfSaved,
                    'signed' => $signed,
                ];
            } else {
                markGibTrendyolQueueResult($dbConfig, $uuid, null, $signed, $err ?: 'PDF indirilemedi', $err);
                $fail[] = [
                    'uuid' => $uuid,
                    'shipmentPackageId' => $pkgId ?: null,
                    'error' => $err ?: 'PDF indirilemedi',
                    'signed' => $signed,
                ];
            }
            // Rate limit safety: GİB API'sini boğmamak için her UUID arasında 500ms bekle
            usleep(500000);
        }

        setResult($result, $resultTitle, $resultFormat, [
            'success' => $ok,
            'failed' => $fail,
        ], 'Toplu PDF İndirme Sonucu');
        $message = 'Toplu PDF indirme tamamlandı. Başarılı: ' . count($ok) . ', Hatalı: ' . count($fail);
        $messageType = empty($fail) ? 'success' : 'error';
    } catch (Exception $e) {
        $message = 'Toplu PDF indirme hatası: ' . $e->getMessage();
        $messageType = 'error';
    }
}

// GİB - Trendyol PDF kuyruğu: indirilenleri DB'den temizle
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'gib_clear_downloaded_trendyol_queue') {
    try {
        @set_time_limit(0);
        @ini_set('max_execution_time', '0');

        $err = null;
        $deleted = clearDownloadedGibTrendyolInvoiceQueue($dbConfig, $err);
        if ($err) {
            throw new RuntimeException('Kuyruk temizlenemedi: ' . $err);
        }
        setResult($result, $resultTitle, $resultFormat, ['deleted' => $deleted], 'Kuyruk Temizleme Sonucu');
        $message = 'İndirilen kuyruk kayıtları görünümden arşivlendi: ' . $deleted
            . '. Paket/UUID idempotency kanıtı korundu.';
        $messageType = 'success';
    } catch (Exception $e) {
        $message = 'Kuyruk temizleme hatası: ' . $e->getMessage();
        $messageType = 'error';
    }
}

// Belgeleri listeleme
if ($gibInvoice && $page === 'list_documents') {
    try {
        $gib = $gibInvoice;
        $startDate = $_GET['start_date'] ?? curdate('d/m/Y', '-30 days');
        $endDate = $_GET['end_date'] ?? curdate('d/m/Y');

        $status = $_GET['status'] ?? '';
        if ($status === 'signed') {
            $gib->onlySigned();
        } elseif ($status === 'unsigned') {
            $gib->onlyUnsigned();
        } elseif ($status === 'deleted') {
            $gib->onlyDeleted();
        }

        if (!empty($_GET['recipient_name'])) {
            $gib->findRecipientName($_GET['recipient_name']);
        }
        if (!empty($_GET['recipient_id'])) {
            $gib->findRecipientId($_GET['recipient_id']);
        }
        if (!empty($_GET['document_id'])) {
            $gib->findDocumentId($_GET['document_id']);
        }
        if (!empty($_GET['ettn'])) {
            $gib->findEttn($_GET['ettn']);
        }

        $sort = $_GET['sort'] ?? 'desc';
        if ($sort === 'asc') {
            $gib->sortAsc();
        } else {
            $gib->sortDesc();
        }

        $docPage = max(1, (int) ($_GET['doc_page'] ?? 1));
        $perPage = (int) ($_GET['per_page'] ?? 50);
        if ($perPage < 1 || $perPage > 200) {
            $perPage = 50;
        }
        $limit = intval($_GET['limit'] ?? 0);
        $offset = intval($_GET['offset'] ?? 0);
        if ($limit > 0) {
            $gib->setLimit($limit, max(0, $offset));
        } else {
            $gib->setLimit($perPage, ($docPage - 1) * $perPage);
        }

        $documents = $gib->getAll($startDate, $endDate);
        $documentsTotal = $gib->rowCount();
        $documentsPage = $docPage;
        $documentsPerPage = $limit > 0 ? $limit : $perPage;
        $amountByUuid = [];
        $uuids = [];
        foreach ($documents as $doc) {
            $u = strtolower(trim((string) ($doc['ettn'] ?? '')));
            if ($u !== '') $uuids[] = $u;
        }
        if ($uuids !== []) {
            $pdoAmtErr = null;
            $pdoAmt = getTrendyolPdo($dbConfig, $pdoAmtErr);
            if ($pdoAmt) {
                $ph = implode(',', array_fill(0, count($uuids), '?'));
                try {
                    $st = $pdoAmt->prepare("SELECT invoice_uuid, total_amount FROM automation_orders
                        WHERE invoice_uuid IN ($ph) AND total_amount IS NOT NULL");
                    $st->execute($uuids);
                    foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                        $amountByUuid[strtolower((string) $row['invoice_uuid'])] = (float) $row['total_amount'];
                    }
                } catch (Throwable) {
                    // liste tutarı yoksa sessizce GİB alanına düş
                }
            }
        }
        foreach ($documents as &$doc) {
            $u = strtolower(trim((string) ($doc['ettn'] ?? '')));
            $raw = $doc['odenecekTutar'] ?? $doc['vergilerDahilToplamTutar'] ?? $doc['toplamTutar'] ?? null;
            if (is_numeric($raw)) {
                $doc['_tutar'] = (float) $raw;
            } elseif ($u !== '' && isset($amountByUuid[$u])) {
                $doc['_tutar'] = $amountByUuid[$u];
            } else {
                $doc['_tutar'] = null;
            }
        }
        unset($doc);
    } catch (Exception $e) {
        $creds = $gibInvoice ? $gibInvoice->getCredentials() : [];
        $dbg = [
            'mode' => $config['mode'] ?? 'unknown',
            'gib' => [
                'hasInstance' => (bool) $gibInvoice,
                'hasToken' => $gibInvoice ? ($gibInvoice->getToken() !== '') : false,
                'username' => (string) ($creds['username'] ?? ''),
            ],
        ];
        // Show debug in result box + browser console (no password printed)
        setResult($result, $resultTitle, $resultFormat, $dbg, 'GİB Debug (Login Durumu)');
        echo "<script>console.log('GİB Debug (Login Durumu):', " . json_encode($dbg, JSON_UNESCAPED_UNICODE) . ");</script>";
        $message = 'Belgeler getirilemedi: ' . $e->getMessage();
        $messageType = 'error';
    }
}

// SMS doğrulama başlat (GİB)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'start_sms') {
    try {
        if (!$gibInvoice) {
            throw new RuntimeException('GİB bağlantısı kurulamadı.');
        }
        $oid = $gibInvoice->startSmsVerification();
        if (!$oid) {
            throw new RuntimeException('SMS doğrulama başlatılamadı (operationId boş).');
        }
        $_SESSION['gib_sms_oid'] = $oid;
        setResult($result, $resultTitle, $resultFormat, ['operationId' => $oid], 'SMS Doğrulama Başlatıldı');
        $message = 'SMS doğrulama başlatıldı. Operasyon ID: ' . $oid;
        $messageType = 'success';
    } catch (Exception $e) {
        $message = 'SMS doğrulama başlatma hatası: ' . $e->getMessage();
        $messageType = 'error';
    }
}

// SMS doğrulama tamamla (GİB) - UUID listesi imzalanır/onaylanır
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'complete_sms') {
    try {
        if (!$gibInvoice) {
            throw new RuntimeException('GİB bağlantısı kurulamadı.');
        }
        $code = trim((string) ($_POST['sms_code'] ?? ''));
        $oid = trim((string) ($_POST['sms_oid'] ?? ''));
        $uuids = parseUuidList((string) ($_POST['sms_uuids'] ?? ''));
        if ($code === '' || $oid === '' || empty($uuids)) {
            throw new RuntimeException('SMS Kodu, Operasyon ID ve UUID listesi zorunludur.');
        }
        if ($gibInvoice->completeSmsVerification($code, $oid, $uuids)) {
            $signedCount = markGibTrendyolQueueSigned($dbConfig, $uuids, $tmpErr);
            setResult($result, $resultTitle, $resultFormat, [
                'signed' => true,
                'rowCount' => $gibInvoice->rowCount(),
                'queueUpdated' => $signedCount,
            ], 'SMS İmzalama Sonucu');
            $message = 'SMS ile imzalama başarılı. Adet: ' . $gibInvoice->rowCount();
            if ($signedCount > 0) {
                $message .= ' (Kuyruk güncellendi: ' . $signedCount . ')';
            }
            $messageType = 'success';
        } else {
            throw new RuntimeException('İmzalama başarısız (GİB false döndü).');
        }
    } catch (\Mlevent\Fatura\Exceptions\FaturaException $e) {
        $resp = $e->getResponse();
        $req = $e->getRequest();
        // İstek payload'u GİB oturum token'ını içerebilir — debug çıktısında maskele.
        if (is_array($req)) {
            foreach (['token', 'sifre', 'parola', 'sifre2'] as $sk) {
                if (isset($req[$sk])) {
                    $req[$sk] = '***';
                }
            }
        }
        $debug = [
            'error' => $e->getMessage(),
            'request' => is_array($req) ? $req : ($req !== null ? (string) $req : null),
            'gib_response' => (is_object($resp) && method_exists($resp, 'get')) ? $resp->get() : $resp,
        ];
        setResult($result, $resultTitle, $resultFormat, $debug, 'SMS İmzalama Debug');
        $message = 'SMS ile imzalama hatası: ' . $e->getMessage();
        $messageType = 'error';
    } catch (Exception $e) {
        $message = 'SMS ile imzalama hatası: ' . $e->getMessage();
        $messageType = 'error';
    }
}

// =====================================================================
//   AUTOMATION (Telegram bot) action handlers
// =====================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'automation_save_config') {
    try {
        require_once __DIR__ . '/automation/db.php';
        $pdoErr = null;
        $pdo = getTrendyolPdo($dbConfig, $pdoErr);
        if (!$pdo) {
            throw new RuntimeException('DB hatası: ' . $pdoErr);
        }
        $existing = automationLoadConfig($pdo);
        $selectedStatuses = $_POST['auto_order_statuses'] ?? ['Delivered'];
        $selectedStatuses = automationNormalizeTrendyolInvoiceStatuses($selectedStatuses);
        $lookbackDays = max(1, min(14, (int) ($_POST['auto_lookback_days'] ?? 14)));
        $submittedBotToken = trim((string) ($_POST['auto_bot_token'] ?? ''));
        $existingBotToken = trim((string) ($existing['bot_token'] ?? ''));
        // Form artık token'ı HTML'e geri basmıyor; boş gelen alan "değiştirme"
        // demektir ve kayıtlı token korunur (gib_save ile aynı davranış).
        $newBotToken = $submittedBotToken !== '' ? $submittedBotToken : $existingBotToken;
        // Telegram update IDs belong to a bot account. Carrying an old bot's
        // offset to a new token can skip that new bot's pending updates.
        $lastTelegramUpdateId = hash_equals($existingBotToken, $newBotToken)
            ? (int) ($existing['last_telegram_update_id'] ?? 0)
            : 0;

        // Chat ID doğrulama: sayısal Telegram ID'leri, virgülle ayrılmış (grup ID'leri negatif olabilir).
        $chatIdRaw = trim((string) ($_POST['auto_chat_id'] ?? ''));
        foreach (array_filter(array_map('trim', explode(',', $chatIdRaw)), 'strlen') as $cid) {
            if (!preg_match('/^-?\d{1,20}$/', $cid)) {
                throw new RuntimeException("Geçersiz Chat ID: \"{$cid}\". Sayısal Telegram ID gir (örn. 123456789 veya grup için -1001234567890), birden fazlaysa virgülle ayır.");
            }
        }

        // Polling saatleri doğrulama: 0-23 arası, virgülle ayrılmış. "abc" gibi girdi
        // intval ile sessizce 0'a dönüp cron'u yalnız gece 00'a kilitliyordu.
        $hoursRaw = trim((string) ($_POST['auto_polling_hours'] ?? '9,14,18'));
        $hourParts = array_values(array_filter(array_map('trim', explode(',', $hoursRaw)), 'strlen'));
        if (!$hourParts) {
            $hourParts = ['9', '14', '18'];
        }
        foreach ($hourParts as $h) {
            if (!ctype_digit($h) || (int) $h > 23) {
                throw new RuntimeException("Geçersiz polling saati: \"{$h}\". 0-23 arası saatleri virgülle ayır (örn. 9,14,18).");
            }
        }

        $ok = automationSaveConfig($pdo, [
            'enabled' => !empty($_POST['auto_enabled']),
            'bot_token' => $newBotToken,
            'chat_id' => $chatIdRaw,
            'polling_hours' => implode(',', $hourParts),
            'auto_approve_under_amount' => (float) ($_POST['auto_approve_under_amount'] ?? 0),
            'order_statuses' => implode(',', $selectedStatuses),
            'lookback_days' => $lookbackDays,
            'last_telegram_update_id' => $lastTelegramUpdateId,
            'last_order_check_at' => $existing['last_order_check_at'] ?? null,
            'last_telegram_poll_at' => $existing['last_telegram_poll_at'] ?? null,
        ]);
        if ($ok) {
            $message = 'Otomasyon ayarları kaydedildi.';
            $messageType = 'success';
        } else {
            throw new RuntimeException('Ayarlar kaydedilemedi.');
        }
    } catch (Exception $e) {
        $message = 'Otomasyon ayar hatası: ' . $e->getMessage();
        $messageType = 'error';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'automation_add_chat_id') {
    try {
        require_once __DIR__ . '/automation/db.php';
        require_once __DIR__ . '/automation/telegram.php';
        $pdoErr = null;
        $pdo = getTrendyolPdo($dbConfig, $pdoErr);
        if (!$pdo) {
            throw new RuntimeException('DB hatası: ' . $pdoErr);
        }
        $addId = trim((string) ($_POST['add_chat_id'] ?? ''));
        if (!preg_match('/^-?\d{1,20}$/', $addId)) {
            throw new RuntimeException('Geçersiz Chat ID.');
        }
        $existing = automationLoadConfig($pdo);
        $ids = telegramParseChatIds((string) ($existing['chat_id'] ?? ''));
        if (!in_array($addId, $ids, true)) {
            $ids[] = $addId;
        }
        $ok = automationSaveConfig($pdo, array_merge($existing, [
            'chat_id' => implode(',', $ids),
        ]));
        if (!$ok) {
            throw new RuntimeException('Chat ID kaydedilemedi.');
        }
        $message = 'Chat ID eklendi: ' . $addId;
        $messageType = 'success';
        $page = 'automation_settings';
    } catch (Exception $e) {
        $message = 'Chat ID ekleme hatası: ' . $e->getMessage();
        $messageType = 'error';
        $page = 'automation_settings';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'automation_test_telegram') {
    try {
        require_once __DIR__ . '/automation/db.php';
        require_once __DIR__ . '/automation/telegram.php';
        $pdoErr = null;
        $pdo = getTrendyolPdo($dbConfig, $pdoErr);
        if (!$pdo) {
            throw new RuntimeException('DB hatası: ' . $pdoErr);
        }
        $cfg = automationLoadConfig($pdo);
        // Use either saved or form-supplied values (helpful before first save).
        $token = trim((string) ($_POST['auto_bot_token'] ?? '')) ?: $cfg['bot_token'];
        $chat = trim((string) ($_POST['auto_chat_id'] ?? '')) ?: $cfg['chat_id'];
        if ($token === '' || $chat === '') {
            throw new RuntimeException('Bot token ve Chat ID gerekli.');
        }
        $err = null;
        $results = telegramBroadcastMessage($token, $chat, "✅ <b>Test mesajı</b>\nFatura otomasyonu bot bağlantısı çalışıyor.", null, $err);
        $okCount = 0;
        foreach ($results as $r) {
            if (!empty($r['response']['ok'])) $okCount++;
        }
        if ($okCount === 0) {
            throw new RuntimeException($err ?: 'Hiç bir chat\'e gönderilemedi.');
        }
        $message = "Test mesajı $okCount chat'e gönderildi (toplam " . count($results) . "). Telegram'ı kontrol et.";
        $messageType = 'success';
    } catch (Exception $e) {
        $message = 'Test mesajı hatası: ' . $e->getMessage();
        $messageType = 'error';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'automation_reconcile_order') {
    try {
        require_once __DIR__ . '/automation/db.php';
        require_once __DIR__ . '/automation/telegram.php';
        require_once __DIR__ . '/automation/state_machine.php';
        $pdoErr = null;
        $pdo = getTrendyolPdo($dbConfig, $pdoErr);
        if (!$pdo) {
            throw new RuntimeException('DB hatasi: ' . $pdoErr);
        }
        $orderId = (int) ($_POST['order_id'] ?? 0);
        $knownUuid = strtolower(trim((string) ($_POST['reconcile_uuid'] ?? '')));
        if ($orderId <= 0) {
            throw new RuntimeException('Gecersiz otomasyon siparis ID.');
        }
        if (($_POST['reconcile_confirm'] ?? '') !== '1') {
            throw new RuntimeException('Uzlastirma onayi verilmedi.');
        }
        if ($knownUuid !== '' && !\Ramsey\Uuid\Uuid::isValid($knownUuid)) {
            throw new RuntimeException('Gecersiz GIB ETTN/UUID degeri.');
        }

        @set_time_limit(0);
        @ini_set('max_execution_time', '0');
        if (!automationAcquireLock($pdo, 15)) {
            throw new RuntimeException('Otomasyon halen islem yurutuyor; uzlastirma yapilmadi.');
        }
        try {
            $inspection = automationReconcileUnknownOrder(
                $pdo,
                $dbConfig,
                $config,
                $orderId,
                $knownUuid !== '' ? $knownUuid : null,
                true
            );
        } finally {
            automationReleaseLock($pdo);
        }

        setResult($result, $resultTitle, $resultFormat, [
            'orderId' => $orderId,
            'uuid' => $inspection['uuid'],
            'status' => $inspection['status'],
            'matchStrength' => $inspection['matchStrength'],
            'delivered' => $inspection['delivered'],
            'deliveryError' => $inspection['deliveryError'],
            'gibMutation' => false,
            'trendyolDelivery' => $inspection['delivered'],
        ], 'Otomasyon GIB Taslak Uzlastirma Sonucu');

        if (!$inspection['signed']) {
            $message = 'GIB taslagi siparisle guvenle uzlastirildi (UUID: '
                . $inspection['uuid'] . '). Taslak imzasiz; batch satirindan Yeni SMS isteyin.';
            $messageType = 'success';
        } elseif ($inspection['delivered']) {
            $message = 'Imzali GIB faturasi siparisle uzlastirildi, PDF indirildi ve Trendyola yuklendi. UUID: '
                . $inspection['uuid'];
            $messageType = 'success';
        } else {
            $message = 'GIB faturasi siparisle guvenle uzlastirildi (UUID: ' . $inspection['uuid']
                . ') fakat teslimat tamamlanamadi: ' . ($inspection['deliveryError'] ?? 'bilinmeyen hata')
                . '. UUID korunuyor; siparis satirindaki yeniden teslimat dugmesini kullanabilirsiniz.';
            $messageType = 'error';
        }
    } catch (Throwable $e) {
        $message = 'Otomasyon GIB uzlastirma hatasi: ' . $e->getMessage();
        $messageType = 'error';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'automation_retry_order') {
    try {
        require_once __DIR__ . '/automation/db.php';
        require_once __DIR__ . '/automation/telegram.php';
        require_once __DIR__ . '/automation/state_machine.php';
        $pdoErr = null;
        $pdo = getTrendyolPdo($dbConfig, $pdoErr);
        if (!$pdo) {
            throw new RuntimeException('DB hatası: ' . $pdoErr);
        }
        $id = (int) ($_POST['order_id'] ?? 0);
        if ($id <= 0) {
            throw new RuntimeException('Geçersiz sipariş ID.');
        }
        if (!automationAcquireLock($pdo, 10)) {
            throw new RuntimeException('Otomasyon şu an başka bir işlem yürütüyor (cron/manuel tetikleme). Birazdan tekrar dene.');
        }
        try {
            $order = automationFindOrderById($pdo, $id);
            if (!$order) {
                throw new RuntimeException('Sipariş bulunamadı.');
            }
            if (($order['state'] ?? '') === 'needs_review') {
                throw new RuntimeException(
                    'İnceleme kuyruğundaki sipariş otomatik kesime alınmaz. Neden: '
                    . (string) ($order['error_message'] ?? 'belge tipi veya alıcı bilgisi uygun değil')
                    . '. GİB e-Fatura / e-İhracat sürecini ayrı yürütün; Retry bu kaydı batch’e geri koymaz.'
                );
            }
            if ($order['state'] !== 'failed') {
                throw new RuntimeException('Sadece başarısız (failed) siparişler yeniden denenebilir (mevcut state: ' . $order['state'] . ').');
            }
            $uuid = (string) ($order['invoice_uuid'] ?? '');
            $packageId = (int) ($order['shipment_package_id'] ?? 0);
            $qErr = null;
            $queueRow = $packageId > 0
                ? getGibTrendyolQueueByPackageId($dbConfig, $packageId, $qErr)
                : null;
            if ($qErr !== null) {
                throw new RuntimeException('Kuyruk kontrolu yapilamadi; yeniden deneme guvenli bicimde durduruldu: ' . $qErr);
            }
            $claimErr = null;
            $packageClaim = $packageId > 0
                ? getGibTrendyolInvoiceClaimByPackageId($dbConfig, $packageId, $claimErr)
                : null;
            if ($claimErr !== null) {
                throw new RuntimeException('Claim kontrolu yapilamadi; yeniden deneme guvenli bicimde durduruldu: ' . $claimErr);
            }
            $batchSigningConfirmed = false;
            $batchId = (int) ($order['batch_id'] ?? 0);
            if ($uuid !== '' && $batchId > 0) {
                $signingBatch = automationFindBatchById($pdo, $batchId);
                $batchSigningConfirmed = is_array($signingBatch)
                    && in_array((string) ($signingBatch['state'] ?? ''), ['sms_completed', 'delivering', 'verified'], true);
                if (!$batchSigningConfirmed) {
                    $signedLog = $pdo->prepare(
                        'SELECT 1 FROM automation_log WHERE batch_id = :batch_id AND to_state = "sms_completed" LIMIT 1'
                    );
                    $signedLog->execute([':batch_id' => $batchId]);
                    $batchSigningConfirmed = (bool) $signedLog->fetchColumn();
                }
            }
            $queueSigningConfirmed = is_array($queueRow)
                && (string) ($queueRow['uuid'] ?? '') === $uuid
                && (int) ($queueRow['signed'] ?? 0) === 1;
            $isSigned = $uuid !== '' && ($queueSigningConfirmed || $batchSigningConfirmed);

            if ($isSigned) {
                // Fatura GİB'de imzalı — sadece teslimat (PDF indir + Trendyol'a yükle) tekrarlanır.
                automationUpdateOrder($pdo, $id, ['retry_count' => (int) $order['retry_count'] + 1]);
                @set_time_limit(0);
                $gib = (isset($gibInvoice) && $gibInvoice) ? $gibInvoice : automationGetGib($config);
                if (!$gib) {
                    throw new RuntimeException(automationGetGibCache()['error'] ?? 'GİB bağlantısı kurulamadı.');
                }
                automationUpdateOrder($pdo, $id, ['error_message' => null]);
                try {
                    automationDeliverOrder($pdo, $dbConfig, $config, $gib, $order);
                    $message = 'Sipariş #' . $id . ' teslimatı tamamlandı: PDF indirildi ve Trendyola yüklendi.';
                    $messageType = 'success';
                } catch (Throwable $e) {
                    automationUpdateOrder($pdo, $id, ['error_message' => $e->getMessage()]);
                    automationTransitionOrder($pdo, $id, $order['state'], 'failed', 'Yeniden teslimat: ' . $e->getMessage(), 'error');
                    throw new RuntimeException('Teslimat yine başarısız: ' . $e->getMessage());
                }
            } else {
                // An unsigned/uncertain draft is still a real fiscal draft. Do
                // not delete only the local evidence and create another one.
                if ($uuid !== '' || is_array($queueRow) || is_array($packageClaim)) {
                    $knownUuid = $uuid !== ''
                        ? $uuid
                        : (string) (($queueRow['uuid'] ?? null) ?: ($packageClaim['uuid'] ?? ''));
                    $claimStatus = is_array($packageClaim) ? (string) ($packageClaim['status'] ?? 'unknown') : '';
                    throw new RuntimeException(
                        'Bu siparis icin mevcut veya sonucu belirsiz bir GIB taslagi var'
                        . ($knownUuid !== '' ? ' (UUID: ' . $knownUuid . ')' : '')
                        . ($claimStatus !== '' ? ' (claim: ' . $claimStatus . ')' : '')
                        . '. Otomatik yeniden kesim yapilmadi. Once GIB taslagini dogrulanmis silme/iptal akisiyla kaldirin.'
                    );
                }
                automationUpdateOrder($pdo, $id, ['retry_count' => (int) $order['retry_count'] + 1]);
                automationUpdateOrder($pdo, $id, [
                    'batch_id' => null,
                    'invoice_uuid' => null,
                    'error_message' => null,
                ]);
                automationTransitionOrder($pdo, $id, $order['state'], 'pending_approval', 'Manuel yeniden deneme: yeni batch ile kesilecek.');
                $message = 'Sipariş #' . $id . ' yeniden kesim kuyruğuna alındı; bir sonraki polling turunda yeni batch\'e girecek.';
                $messageType = 'success';
            }
        } finally {
            automationReleaseLock($pdo);
        }
    } catch (Exception $e) {
        $message = 'Yeniden deneme hatası: ' . $e->getMessage();
        $messageType = 'error';
    }
}

if (($_GET['action'] ?? '') === 'export_needs_review') {
    require_once __DIR__ . '/automation/db.php';
    $pdoErr = null;
    $pdo = getTrendyolPdo($dbConfig, $pdoErr);
    if ($pdo) {
        $rows = automationListRecentOrders($pdo, 500, 'needs_review');
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="kesilmeyenler-' . date('Ymd-His') . '.csv"');
        $out = fopen('php://output', 'w');
        fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
        fputcsv($out, ['id', 'siparis_no', 'paket_id', 'musteri', 'tutar', 'para', 'neden', 'guncelleme', 'ozet'], ';');
        foreach ($rows as $r) {
            $orderNo = (string) ($r['trendyol_order_number'] ?? '');
            $pkg = (string) ($r['shipment_package_id'] ?? '');
            $summary = trim($orderNo . ' / paket ' . $pkg . ' / ' . (string) ($r['error_message'] ?? ''));
            fputcsv($out, [
                $r['id'] ?? '',
                $orderNo,
                $pkg,
                $r['customer_name'] ?? '',
                $r['total_amount'] ?? '',
                $r['currency'] ?? '',
                $r['error_message'] ?? '',
                $r['updated_at'] ?? '',
                $summary,
            ], ';');
        }
        fclose($out);
        exit;
    }
}

// PDF indirme — auth gerekli (downloads/ klasörü .htaccess ile engellendi)
if ((($_GET['action'] ?? '') === 'download_pdf') || ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'download_pdf')) {
    try {
        $uuid = trim((string) ($_GET['uuid'] ?? $_POST['uuid'] ?? ''));
        // UUID format kontrolü (path traversal koruma)
        if (!preg_match('/^[a-f0-9-]{8,64}$/i', $uuid)) {
            throw new RuntimeException('Geçersiz UUID.');
        }
        // DB'den pdf_path'i al (uuid'den path çıkarma yerine güvenli lookup)
        $pdoErr = null;
        $pdo = getTrendyolPdo($dbConfig, $pdoErr);
        if (!$pdo) {
            throw new RuntimeException('DB hatası: ' . $pdoErr);
        }
        $stmt = $pdo->prepare('SELECT pdf_path FROM gib_trendyol_invoice_queue WHERE uuid = :u LIMIT 1');
        $stmt->execute([':u' => $uuid]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $pdfPath = $row ? (string) ($row['pdf_path'] ?? '') : '';
        if ($pdfPath === '' || !is_file($pdfPath)) {
            // Fallback: standart konum (downloads/gib_pdfs/{uuid|packageId}.pdf)
            $candidates = [
                __DIR__ . '/../downloads/gib_pdfs/' . $uuid . '.pdf',
            ];
            // automation_orders'tan packageId bul
            $stmt2 = $pdo->prepare('SELECT shipment_package_id FROM automation_orders WHERE invoice_uuid = :u LIMIT 1');
            $stmt2->execute([':u' => $uuid]);
            $r2 = $stmt2->fetch(PDO::FETCH_ASSOC);
            if ($r2 && !empty($r2['shipment_package_id'])) {
                $candidates[] = __DIR__ . '/../downloads/gib_pdfs/' . (int) $r2['shipment_package_id'] . '.pdf';
            }
            foreach ($candidates as $c) {
                if (is_file($c)) { $pdfPath = $c; break; }
            }
        }
        // Real path check — path traversal koruma + sibling dir bypass kapama
        // ("downloads" prefix'i "downloads_backup" gibi sibling'i de geçirir → DIRECTORY_SEPARATOR ekle)
        $realPath = realpath($pdfPath);
        $allowedBase = realpath(__DIR__ . '/../downloads');
        if ($allowedBase !== false) {
            $allowedBase = rtrim($allowedBase, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        }
        if (!$realPath || !$allowedBase || strncmp($realPath, $allowedBase, strlen($allowedBase)) !== 0) {
            throw new RuntimeException('PDF bulunamadı veya yetkisiz yol.');
        }
        if (!is_file($realPath)) {
            throw new RuntimeException('PDF dosyası bulunamadı.');
        }
        // Stream PDF
        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="' . basename($realPath) . '"');
        header('Content-Length: ' . filesize($realPath));
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store');
        readfile($realPath);
        exit;
    } catch (Exception $e) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=UTF-8');
        echo 'PDF indirme hatası: ' . $e->getMessage();
        exit;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'automation_cleanup_records') {
    try {
        if (trim((string) ($_POST['confirm_text'] ?? '')) !== 'SIL') {
            throw new RuntimeException('Onay için SIL yazılmadı; kayıtlar silinmedi.');
        }
        require_once __DIR__ . '/automation/db.php';
        $pdoErr = null;
        $pdo = getTrendyolPdo($dbConfig, $pdoErr);
        if (!$pdo) {
            throw new RuntimeException('DB hatası: ' . $pdoErr);
        }
        // Kilit: cron bir batch işlerken kayıtları silersek GİB'de izlenemeyen
        // öksüz taslaklar oluşur — işlem bitene kadar bekle veya vazgeç.
        if (!automationAcquireLock($pdo, 10)) {
            throw new RuntimeException('Otomasyon şu an başka bir işlem yürütüyor. Birazdan tekrar dene.');
        }
        try {
            $activeCount = (int) $pdo->query(
                "SELECT COUNT(*) FROM automation_orders
                 WHERE state NOT IN ('verified', 'rejected', 'failed', 'postponed', 'needs_review')"
            )->fetchColumn();
            if ($activeCount > 0) {
                throw new RuntimeException(
                    "{$activeCount} aktif veya sonucu belirsiz siparis var; mali izler silinmedi. "
                    . 'Once akislar tamamlanmali ve creation_unknown kayitlari GIB ile uzlastirilmalidir.'
                );
            }

            // Legacy rows may predate package claims. If their queue evidence was
            // removed in an older release, the order row is the last duplicate-
            // prevention trace and must not be bulk-deleted.
            $unprotectedUuidCount = (int) $pdo->query(
                "SELECT COUNT(*)
                 FROM automation_orders o
                 LEFT JOIN gib_trendyol_invoice_queue q
                   ON q.uuid = o.invoice_uuid OR q.shipment_package_id = o.shipment_package_id
                 LEFT JOIN gib_trendyol_invoice_claims c
                   ON c.shipment_package_id = o.shipment_package_id
                 WHERE o.invoice_uuid IS NOT NULL AND o.invoice_uuid <> ''
                   AND q.uuid IS NULL AND c.shipment_package_id IS NULL"
            )->fetchColumn();
            if ($unprotectedUuidCount > 0) {
                throw new RuntimeException(
                    "{$unprotectedUuidCount} eski fatura kaydinin baska idempotency kaniti yok; "
                    . 'cift fatura riski nedeniyle otomasyon kayitlari silinmedi.'
                );
            }

            // All data deletes are one InnoDB transaction; an intermediate DB
            // error cannot leave only part of the automation history removed.
            $pdo->beginTransaction();
            try {
                $pdo->exec('DELETE FROM automation_log');
                $pdo->exec('DELETE FROM automation_orders');
                $pdo->exec('DELETE FROM automation_batches');
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $e;
            }

            // AUTO_INCREMENT DDL implicitly commits in MySQL. Reset counters
            // only after the atomic delete and treat it as cosmetic/best-effort.
            foreach (['automation_log', 'automation_orders', 'automation_batches'] as $table) {
                try {
                    $pdo->exec("ALTER TABLE {$table} AUTO_INCREMENT = 1");
                } catch (Throwable $e) {
                    error_log("automation cleanup AUTO_INCREMENT reset failed for {$table}: " . $e->getMessage());
                }
            }
        } finally {
            automationReleaseLock($pdo);
        }
        $message = '🧹 Otomasyon kayıtları (orders/batches/log) temizlendi. Config dokunulmadı.';
        $messageType = 'success';
    } catch (Exception $e) {
        $message = 'Temizleme hatası: ' . $e->getMessage();
        $messageType = 'error';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'automation_cleanup_pdfs') {
    try {
        if (trim((string) ($_POST['confirm_text'] ?? '')) !== 'SIL') {
            throw new RuntimeException('Onay için SIL yazılmadı; PDF’ler silinmedi.');
        }
        require_once __DIR__ . '/automation/db.php';
        $pdfDir = __DIR__ . '/../downloads/gib_pdfs';
        if (!is_dir($pdfDir)) {
            throw new RuntimeException('PDF dizini yok: ' . $pdfDir);
        }
        // Kilit: cron tam bu sırada PDF indirip Trendyol'a yüklüyor olabilir.
        $pdoErr = null;
        $lockPdo = getTrendyolPdo($dbConfig, $pdoErr);
        if ($lockPdo && !automationAcquireLock($lockPdo, 10)) {
            throw new RuntimeException('Otomasyon şu an başka bir işlem yürütüyor. Birazdan tekrar dene.');
        }
        try {
            $deleted = 0;
            foreach (glob($pdfDir . '/*.{pdf,html,zip}', GLOB_BRACE) ?: [] as $f) {
                if (@unlink($f)) {
                    $deleted++;
                }
            }
        } finally {
            if ($lockPdo) {
                automationReleaseLock($lockPdo);
            }
        }
        $message = "🗑️ {$deleted} dosya silindi (downloads/gib_pdfs/).";
        $messageType = 'success';
    } catch (Exception $e) {
        $message = 'PDF silme hatası: ' . $e->getMessage();
        $messageType = 'error';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'automation_cleanup_queue') {
    try {
        require_once __DIR__ . '/automation/db.php';
        $pdoErr = null;
        $pdo = getTrendyolPdo($dbConfig, $pdoErr);
        if (!$pdo) {
            throw new RuntimeException('DB hatası: ' . $pdoErr);
        }
        if (!automationAcquireLock($pdo, 10)) {
            throw new RuntimeException('Otomasyon şu an başka bir işlem yürütüyor. Birazdan tekrar dene.');
        }
        try {
            $archiveError = null;
            $archived = archiveGibTrendyolInvoiceQueue($dbConfig, $archiveError);
            if ($archiveError !== null) {
                throw new RuntimeException('Kuyruk arşivlenemedi: ' . $archiveError);
            }
        } finally {
            automationReleaseLock($pdo);
        }
        $message = '🗄️ GİB-Trendyol kuyruğu görünümden arşivlendi (' . $archived
            . ' kayıt). Paket/UUID idempotency kanıtları silinmedi.';
        $messageType = 'success';
    } catch (Exception $e) {
        $message = 'Kuyruk temizleme hatası: ' . $e->getMessage();
        $messageType = 'error';
    }
}

/**
 * Cron output'undan hassas tokenları temizle (display'e gitmeden önce).
 * Guzzle exception mesajlarında Bearer/Basic auth header'lar leak edebilir.
 */
function sanitizeCronOutput(string $output): string
{
    // Bearer / Basic auth token'ları maskele
    $output = preg_replace('/Bearer\s+[A-Za-z0-9._\-=+\/]+/i', 'Bearer ***', $output);
    $output = preg_replace('/Basic\s+[A-Za-z0-9+\/=]+/i', 'Basic ***', $output);
    // URL'lerdeki Telegram bot token'ları (https://api.telegram.org/bot{TOKEN}/...)
    $output = preg_replace('#/bot\d{6,}:[A-Za-z0-9_\-]{20,}#', '/bot***', $output);
    // GİB session token'ları (URL içinde token= query param)
    $output = preg_replace('/([?&]token=)[A-Za-z0-9]{20,}/i', '$1***', $output);
    return $output;
}

// Manuel cron tetikleyici: Trendyol siparişlerini şimdi çek
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'automation_trigger_orders') {
    try {
        // Batch işleme (taslak + SMS sonrası indirme/upload) sipariş başına dakikalar
        // sürebilir; 120 sn'de ölen süreç batch'i ara state'te sıkıştırıyordu.
        @set_time_limit(0);
        @ini_set('max_execution_time', '0');
        if (!defined('AUTOMATION_INTERNAL_INVOKE')) define('AUTOMATION_INTERNAL_INVOKE', true);
        require_once __DIR__ . '/../cron/automation_poll_orders.php';
        $output = runAutomationPollOrders(true, $dbConfig, $config);
        $message = "🔄 Sipariş polling tetiklendi. Çıktı:\n" . sanitizeCronOutput($output);
        $messageType = 'success';
    } catch (Exception $e) {
        $message = 'Polling hatası: ' . sanitizeCronOutput($e->getMessage());
        $messageType = 'error';
    }
}

// Manuel cron tetikleyici: Telegram update'leri şimdi işle
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'automation_trigger_telegram') {
    try {
        // Telegram update işleme batch onayı/SMS imzalamayı tetikleyebilir — bunlar
        // uzun sürer; 120 sn'de ölen süreç batch'i ara state'te sıkıştırıyordu.
        @set_time_limit(0);
        @ini_set('max_execution_time', '0');
        if (!defined('AUTOMATION_INTERNAL_INVOKE')) define('AUTOMATION_INTERNAL_INVOKE', true);
        require_once __DIR__ . '/../cron/automation_poll_telegram.php';
        $output = runAutomationPollTelegram($dbConfig, $config);
        $message = "📥 Telegram polling tetiklendi. Çıktı:\n" . sanitizeCronOutput($output);
        $messageType = 'success';
    } catch (Exception $e) {
        $message = 'Telegram polling hatası: ' . sanitizeCronOutput($e->getMessage());
        $messageType = 'error';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'automation_test_single') {
    try {
        require_once __DIR__ . '/automation/db.php';
        require_once __DIR__ . '/automation/telegram.php';
        require_once __DIR__ . '/automation/state_machine.php';
        $pdoErr = null;
        $pdo = getTrendyolPdo($dbConfig, $pdoErr);
        if (!$pdo) {
            throw new RuntimeException('DB hatası: ' . $pdoErr);
        }
        $orderId = (int) ($_POST['order_id'] ?? 0);
        if ($orderId <= 0) {
            throw new RuntimeException('Geçersiz sipariş ID.');
        }
        // createDraft + SMS başlatma dakikayı aşabilir; varsayılan web limiti
        // süreci ortada öldürüp batch'i ara state'te bırakmasın.
        @set_time_limit(0);
        @ini_set('max_execution_time', '0');
        // Cron poll'leri ile aynı kilit: aynı sipariş hem test batch'ine hem cron
        // batch'ine girip GİB'de çift taslak oluşmasın.
        if (!automationAcquireLock($pdo, 10)) {
            throw new RuntimeException('Otomasyon şu an başka bir işlem yürütüyor (cron veya manuel tetikleme). Birazdan tekrar dene.');
        }
        try {
            $order = automationFindOrderById($pdo, $orderId);
            if (!$order) {
                throw new RuntimeException('Sipariş bulunamadı.');
            }
            if ($order['state'] !== 'pending_approval') {
                throw new RuntimeException('Sadece onay bekleyen siparişler test edilebilir (mevcut state: ' . $order['state'] . ').');
            }
            $auto = automationLoadConfig($pdo);
            if (empty($auto['bot_token']) || empty($auto['chat_id'])) {
                throw new RuntimeException('Telegram bot ayarları yapılmamış.');
            }
            // 1 siparişlik yeni bir batch oluştur
            $newBatchId = automationCreateBatch($pdo, 1);
            $pdo->prepare('UPDATE automation_orders SET batch_id = :bid WHERE id = :oid')
                ->execute([':bid' => $newBatchId, ':oid' => $orderId]);
            automationLogBatch($pdo, $newBatchId, null, 'pending_approval', 'Tek sipariş test (Order #' . $orderId . ').');
            // Direkt approve + işle
            automationTransitionBatch($pdo, $newBatchId, 'pending_approval', 'approved', 'Manuel test başlatıldı.');
            $testStarted = automationProcessApprovedBatch($pdo, $dbConfig, $config, $auto, $newBatchId);
            if (!$testStarted) {
                $failedBatch = automationFindBatchById($pdo, $newBatchId);
                throw new RuntimeException(
                    'Test batch SMS asamasina ulasamadi'
                    . (!empty($failedBatch['error_message']) ? ': ' . $failedBatch['error_message'] : '.')
                    . ' Dashboard siparis detayini ve GIB taslaklarini kontrol edin.'
                );
            }
            $message = '⚡ Test batch #' . $newBatchId . ' başlatıldı (Sipariş #' . $orderId . '). Telegram\'a SMS kodu girmen için mesaj geldi.';
            $messageType = 'success';
        } finally {
            automationReleaseLock($pdo);
        }
    } catch (Exception $e) {
        $message = 'Test hatası: ' . $e->getMessage();
        $messageType = 'error';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'automation_exclude_from_batch') {
    try {
        require_once __DIR__ . '/automation/db.php';
        $pdoErr = null;
        $pdo = getTrendyolPdo($dbConfig, $pdoErr);
        if (!$pdo) {
            throw new RuntimeException('DB hatası: ' . $pdoErr);
        }
        $id = (int) ($_POST['order_id'] ?? 0);
        $reason = trim((string) ($_POST['exclude_reason'] ?? 'Operatör onay öncesi batch’ten çıkardı.'));
        if ($id <= 0) {
            throw new RuntimeException('Geçersiz sipariş ID.');
        }
        if (!automationAcquireLock($pdo, 10)) {
            throw new RuntimeException('Otomasyon şu an başka bir işlem yürütüyor. Birazdan tekrar dene.');
        }
        try {
            $resultInfo = automationExcludePendingOrderFromBatch($pdo, $id, $reason);
        } finally {
            automationReleaseLock($pdo);
        }
        $message = 'Sipariş #' . $id . ' batch’ten çıkarıldı (kesilmeyecek).';
        if (!empty($resultInfo['batch_closed'])) {
            $message .= ' Batch’te bekleyen sipariş kalmadığı için batch kapatıldı.';
        } elseif (!empty($resultInfo['batch_id'])) {
            $message .= ' Kalan: ' . (int) $resultInfo['remaining'] . ' sipariş. Telegram’dan Hepsini Kes hâlâ kalanları keser.';
        }
        $messageType = 'success';
        $page = 'automation_dashboard';
    } catch (Exception $e) {
        $message = 'Batch’ten çıkarma hatası: ' . $e->getMessage();
        $messageType = 'error';
        $page = 'automation_dashboard';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'automation_cancel_order') {
    try {
        require_once __DIR__ . '/automation/db.php';
        $pdoErr = null;
        $pdo = getTrendyolPdo($dbConfig, $pdoErr);
        if (!$pdo) {
            throw new RuntimeException('DB hatası: ' . $pdoErr);
        }
        $id = (int) ($_POST['order_id'] ?? 0);
        if ($id <= 0) {
            throw new RuntimeException('Geçersiz sipariş ID.');
        }
        // Kilit: cron bir batch işlerken iptal yazıp yarışa girmeyelim (iptal
        // cron'un koşulsuz state geçişleriyle ezilebilirdi).
        if (!automationAcquireLock($pdo, 10)) {
            throw new RuntimeException('Otomasyon şu an başka bir işlem yürütüyor. Birazdan tekrar dene.');
        }
        try {
            $order = automationFindOrderById($pdo, $id);
            if (!$order) {
                throw new RuntimeException('Sipariş bulunamadı.');
            }
            if ($order['state'] === 'rejected') {
                throw new RuntimeException('Sipariş zaten iptal edilmiş.');
            }
            automationExcludePendingOrderFromBatch($pdo, $id, 'Manuel iptal / batch’ten çıkarma.');
        } finally {
            automationReleaseLock($pdo);
        }
        $message = 'Sipariş #' . $id . ' iptal edildi (kesilmeyecek). Kalan siparişler Telegram Hepsini Kes ile kesilir.';
        $messageType = 'success';
    } catch (Exception $e) {
        $message = 'İptal hatası: ' . $e->getMessage();
        $messageType = 'error';
    }
}

// Dashboard'dan doğrudan SMS kodu girme — Telegram polling'i beklemeden, bekleyen
// batch'i anında imzalar. Polling/offset/çift-tüketici yarışını tamamen atlar ve
// kullanıcıya anında geri bildirim verir (sessiz kalmaz).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'automation_submit_sms') {
    try {
        require_once __DIR__ . '/automation/db.php';
        require_once __DIR__ . '/automation/telegram.php';
        require_once __DIR__ . '/automation/state_machine.php';
        $pdoErr = null;
        $pdo = getTrendyolPdo($dbConfig, $pdoErr);
        if (!$pdo) {
            throw new RuntimeException('DB hatası: ' . $pdoErr);
        }
        $batchId = (int) ($_POST['batch_id'] ?? 0);
        $code = trim((string) ($_POST['sms_code'] ?? ''));
        if ($batchId <= 0) {
            throw new RuntimeException('Geçersiz batch.');
        }
        if (!preg_match('/^[A-Za-z0-9]{6}$/', $code)) {
            throw new RuntimeException('SMS kodu 6 karakter alfanümerik olmalı (ör. DMP2BG).');
        }
        // İmza + PDF indirme + Trendyol upload dakikalar sürebilir.
        @set_time_limit(0);
        @ini_set('max_execution_time', '0');
        // Cron ile aynı kilit: eşzamanlı işlemeyle yarışmasın.
        if (!automationAcquireLock($pdo, 15)) {
            throw new RuntimeException('Otomasyon şu an başka bir işlem yürütüyor (cron). Birazdan tekrar dene.');
        }
        try {
            $batch = automationFindBatchById($pdo, $batchId);
            if (!$batch) {
                throw new RuntimeException('Batch bulunamadı.');
            }
            if ($batch['state'] !== 'waiting_sms_code') {
                throw new RuntimeException('Bu batch SMS kodu beklemiyor (durum: ' . $batch['state'] . ').');
            }
            $auto = automationLoadConfig($pdo);
            $ok = automationProcessSmsCodeBatch($pdo, $dbConfig, $config, $auto, $batchId, $code);
            $newState = automationFindBatchById($pdo, $batchId)['state'] ?? '?';
            if ($ok && $newState === 'verified') {
                $message = '✅ Batch #' . $batchId . ' imzalandı ve Trendyola yüklendi.';
                $messageType = 'success';
            } elseif ($ok) {
                $message = 'Batch #' . $batchId . ' işlendi (durum: ' . $newState . ').';
                $messageType = 'success';
            } else {
                $message = 'Batch #' . $batchId . ' imzalanamadı (durum: ' . $newState . '). '
                    . 'Kod yanlış/eski olabilir ya da GİB oturumu uyuşmadı — batch loglarına bakın.';
                $messageType = 'error';
            }
        } finally {
            automationReleaseLock($pdo);
        }
    } catch (Exception $e) {
        $message = 'SMS imzalama hatası: ' . $e->getMessage();
        $messageType = 'error';
    }
}

// Batch için SMS'i yeniden başlat — kod süresi geçmiş waiting_sms_code veya SMS
// aşamasında failed olmuş batch'in MEVCUT taslaklarıyla yeni kod ister (kopya yok).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'automation_restart_sms') {
    try {
        require_once __DIR__ . '/automation/db.php';
        require_once __DIR__ . '/automation/telegram.php';
        require_once __DIR__ . '/automation/state_machine.php';
        $pdoErr = null;
        $pdo = getTrendyolPdo($dbConfig, $pdoErr);
        if (!$pdo) {
            throw new RuntimeException('DB hatası: ' . $pdoErr);
        }
        $batchId = (int) ($_POST['batch_id'] ?? 0);
        if ($batchId <= 0) {
            throw new RuntimeException('Geçersiz batch.');
        }
        if (!automationAcquireLock($pdo, 15)) {
            throw new RuntimeException('Otomasyon şu an başka bir işlem yürütüyor (cron). Birazdan tekrar dene.');
        }
        try {
            // Web isteği zaten GİB'e login olmuş durumda ($gibInvoice) — ikinci login yapma.
            if (isset($gibInvoice) && $gibInvoice) {
                $gibCache = &automationGetGibCache();
                if ($gibCache['gib'] === null) {
                    $gibCache['gib'] = $gibInvoice;
                }
            }
            $auto = automationLoadConfig($pdo);
            $rsErr = null;
            if (!automationRestartSmsForBatch($pdo, $dbConfig, $config, $auto, $batchId, $rsErr)) {
                throw new RuntimeException($rsErr ?: 'SMS yeniden başlatılamadı.');
            }
            $message = '📲 Yeni SMS gönderildi (Batch #' . $batchId . '). Telefonuna gelen 6 karakterli kodu aşağıdaki kutuya gir.';
            $messageType = 'success';
        } finally {
            automationReleaseLock($pdo);
        }
    } catch (Exception $e) {
        $message = 'SMS yeniden başlatma hatası: ' . $e->getMessage();
        $messageType = 'error';
    }
}
