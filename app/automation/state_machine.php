<?php
declare(strict_types=1);

/**
 * Batch state machine — N siparişi tek SMS ile imzalar.
 *
 * Batch akışı:
 *   pending_approval ─ user: ✅ Hepsini Kes ─▶ approved
 *                    ─ user: ❌ Hepsini Atla ─▶ rejected
 *
 *   approved ─▶ creating_invoices (her order için createDraft loop)
 *            ─▶ invoices_created (tüm UUID'ler hazır)
 *            ─▶ sms_started (tek startSmsVerification → operationId)
 *            ─▶ waiting_sms_code
 *
 *   waiting_sms_code + SMS code ─▶ sms_completed (completeSmsVerification(code, oid, [uuids]))
 *                               ─▶ delivering (her order için PDF indir + Trendyol upload)
 *                               ─▶ verified (terminal; per-order failure tolerant)
 *
 * Order state'leri batch state'iyle paralel ilerler. Bir order fail olursa diğerleri devam eder.
 */

use Mlevent\Fatura\Enums\DocumentType;
use Mlevent\Fatura\Exceptions\BadResponseException;
use Mlevent\Fatura\Gib;
use Mlevent\Fatura\Models\InvoiceModel;

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/telegram.php';
require_once __DIR__ . '/integrity.php';

function automationBuildInvoiceArrayFromOrder(array $order, ?string $overrideTarih = null): array
{
    [$orderTarih, $saat] = trendyolDateParts((int) ($order['orderDate'] ?? 0));
    $tarih = $overrideTarih ?? $orderTarih;
    $orderReference = trendyolGibOrderReferenceFields($order);
    $invoiceAddress = $order['invoiceAddress'] ?? [];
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

    $lines = $order['lines'] ?? [];
    $malHizmetListe = [];
    foreach ($lines as $line) {
        if (!is_array($line)) {
            continue;
        }
        $malHizmetListe[] = automationBuildInvoiceLine($line);
    }
    $invoice['malHizmetListe'] = $malHizmetListe;
    return $invoice;
}

function &automationGetGibCache(): array
{
    static $cache = ['gib' => null, 'error' => null];
    return $cache;
}

function automationGetGib(array $config): mixed
{
    $cache = &automationGetGibCache();
    if ($cache['gib'] !== null) {
        return $cache['gib'];
    }
    $err = null;
    $gib = createGib(DocumentType::Invoice, $config, $err);
    if (!$gib) {
        $cache['error'] = $err ?: 'GİB bağlantısı kurulamadı.';
        return null;
    }
    $cache['gib'] = $gib;
    return $gib;
}

/**
 * Bir batch'i onaylanmış kabul edip işle:
 *  - Her order için createDraft (failure tolerant)
 *  - Toplanan UUID'ler için TEK startSmsVerification
 *  - Batch state ← waiting_sms_code, Telegram kullanıcıya "SMS kodu yaz" mesajı
 */
function automationProcessApprovedBatch(PDO $pdo, array $dbConfig, array $config, array $autoCfg, int $batchId): bool
{
    $batch = automationFindBatchById($pdo, $batchId);
    if (!$batch || $batch['state'] !== 'approved') {
        return false;
    }
    $orders = automationGetBatchOrders($pdo, $batchId);
    if (!$orders) {
        automationTransitionBatch($pdo, $batchId, 'approved', 'failed', 'Batch boş, sipariş yok.', 'error');
        return false;
    }

    // Atomic claim: stale/parallel bir worker ayni batch icin ikinci kez GIB
    // createDraft dongusune giremez.
    if (!automationTransitionBatchIfState($pdo, $batchId, 'approved', 'creating_invoices', 'Taslaklar oluşturuluyor.')) {
        return false;
    }

    $gib = automationGetGib($config);
    if (!$gib) {
        $err = automationGetGibCache()['error'] ?? 'GİB bağlantı hatası';
        automationTransitionBatch($pdo, $batchId, 'creating_invoices', 'failed', $err, 'error');
        automationNotifyBatchFailure($autoCfg, $batch, $err);
        return false;
    }

    $uuids = [];
    $failedOrders = [];
    $skippedByState = 0;
    $unknownCreationCount = 0;
    foreach ($orders as $order) {
        // Batch onayı kullanıcının tekil kararlarını ezmemeli: dashboard'dan iptal
        // edilen (rejected) veya bir şekilde işlenmiş sipariş için taslak kesme.
        if (($order['state'] ?? '') !== 'pending_approval') {
            $skippedByState++;
            automationLog($pdo, (int) $order['id'], $order['state'], $order['state'],
                'Batch işlenirken atlandı (state=' . $order['state'] . ', taslak kesilmedi).');
            continue;
        }

        $orderId = (int) $order['id'];
        if (!automationTransitionOrderIfState(
            $pdo,
            $orderId,
            'pending_approval',
            'creating_invoice',
            'Siparis atomik olarak taslak olusturma icin ayrildi.'
        )) {
            $skippedByState++;
            continue;
        }

        $createdUuid = '';
        $claimToken = '';
        $requestStarted = false;
        $orderPersisted = false;
        $claimAcquisitionUncertain = false;
        $packageId = (int) ($order['shipment_package_id'] ?? 0);
        try {
            $rawJson = (string) ($order['order_data_json'] ?? '');
            $orderData = $rawJson !== '' ? json_decode($rawJson, true) : null;
            if (!is_array($orderData)) {
                throw new RuntimeException('Sipariş verisi okunamadı.');
            }
            $invoiceArr = automationBuildInvoiceArrayFromOrder($orderData);
            if (!automationIsValidVknTckn($invoiceArr['vknTckn'] ?? '')) {
                throw new RuntimeException('Müşteri VKN/TCKN yok.');
            }
            if (empty($invoiceArr['malHizmetListe'])) {
                throw new RuntimeException('Siparişte ürün satırı yok.');
            }
            $model = InvoiceModel::new($invoiceArr);

            // Belge tipi + parasal tutarlilik createDraft'tan ONCE dogrulanir.
            // Boylece yanlis belge/tutar GIB'de taslak dahi olusturmaz.
            automationAssertInvoiceIntegrity($orderData, $order, $model);

            if ($packageId <= 0) {
                throw new RuntimeException('shipmentPackageId yok; cift fatura kontrolu yapilamadi.');
            }
            if (!empty($order['invoice_uuid'])) {
                throw new RuntimeException('Siparis kaydinda zaten invoice_uuid var; yeni taslak olusturulmadi.');
            }

            // Poll ile onay arasinda manuel akis ayni paket icin fatura kesmis
            // olabilir. Dis GIB cagrisi oncesinde kuyruğu tekrar ve fail-closed oku.
            $qErr = null;
            $existingQueue = getGibTrendyolQueueByPackageId($dbConfig, $packageId, $qErr);
            if ($qErr !== null) {
                throw new RuntimeException('Kuyruk idempotency kontrolu yapilamadi: ' . $qErr);
            }
            if ($existingQueue) {
                throw new RuntimeException(
                    'Bu paket icin zaten fatura kuyruk kaydi var; yeni taslak olusturulmadi (UUID: '
                    . (string) ($existingQueue['uuid'] ?? '?') . ').'
                );
            }

            $claimErr = null;
            $claimToken = (string) (beginGibTrendyolInvoiceClaim($dbConfig, $packageId, $claimErr) ?? '');
            if ($claimToken === '') {
                // A conflicting/unreadable durable claim means another attempt
                // may already have reached GIB. It is not a normal retryable
                // validation failure even though this worker sent no request.
                $claimAcquisitionUncertain = true;
                throw new RuntimeException('Paket icin GIB olusturma claim alinamadi: ' . ($claimErr ?? '?'));
            }

            $requestStarted = true;
            if (!$gib->createDraft($model)) {
                throw new RuntimeException('GİB createDraft false döndü.');
            }
            $createdUuid = (string) $model->getUuid();
            if ($createdUuid === '') {
                throw new RuntimeException('UUID alınamadı.');
            }

            // mlevent kuyruğuna da ekle (manuel akışlarla uyumlu)
            $qErr = null;
            $queueSaved = upsertGibTrendyolInvoiceQueue($dbConfig, [
                'uuid' => $createdUuid,
                'shipment_package_id' => $packageId,
                'order_number' => (string) ($order['trendyol_order_number'] ?? ''),
                'line_count' => count($invoiceArr['malHizmetListe']),
                'created_at' => (new DateTimeImmutable())->format('Y-m-d H:i:s'),
                'downloaded_at' => null,
                'pdf_path' => null,
                'signed' => 0,
                'last_error' => null,
            ], $qErr);
            if (!$queueSaved || $qErr !== null) {
                throw new RuntimeException(
                    'GIB taslagi olustu (UUID: ' . $createdUuid . ') fakat idempotency kuyruguna kaydedilemedi: '
                    . ($qErr ?? 'bilinmeyen DB hatasi')
                );
            }

            // ON DUPLICATE KEY UPDATE, paket unique cakismasinda mevcut satirin
            // UUID'sini degistirmez. Sessiz eslesme sapmasini yeniden okuyup yakala.
            $verifyErr = null;
            $savedQueue = getGibTrendyolQueueByPackageId($dbConfig, $packageId, $verifyErr);
            if ($verifyErr !== null || !is_array($savedQueue)
                || (string) ($savedQueue['uuid'] ?? '') !== $createdUuid) {
                throw new RuntimeException(
                    'GIB taslagi olustu (UUID: ' . $createdUuid . ') fakat paket-kuyruk UUID eslesmesi dogrulanamadi'
                    . ($verifyErr ? ': ' . $verifyErr : '.')
                );
            }

            if (!automationTransitionOrderIfState(
                $pdo,
                $orderId,
                'creating_invoice',
                'invoice_created',
                'UUID: ' . $createdUuid,
                'info',
                [
                    'invoice_uuid' => $createdUuid,
                    'customer_tckn' => $invoiceArr['vknTckn'],
                    'error_message' => null,
                ]
            )) {
                throw new RuntimeException(
                    'GIB taslagi olustu (UUID: ' . $createdUuid . ') fakat siparis state/UUID kaydi atomik tamamlanamadi.'
                );
            }
            $orderPersisted = true;

            $claimErr = null;
            if (!completeGibTrendyolInvoiceClaim(
                $dbConfig,
                $packageId,
                $claimToken,
                $createdUuid,
                $claimErr
            )) {
                throw new RuntimeException(
                    'GIB taslagi ve yerel kayit olustu fakat package claim tamamlanamadi: ' . ($claimErr ?? '?')
                );
            }
            $uuids[] = $createdUuid;
        } catch (Throwable $e) {
            $errorMessage = $e->getMessage();
            $creationUnknown = $claimAcquisitionUncertain
                || automationCreationFailureIsUncertain($e, $requestStarted);

            if ($claimToken !== '') {
                $claimErr = null;
                if ($creationUnknown) {
                    $claimOk = markGibTrendyolInvoiceClaimUncertain(
                        $dbConfig,
                        $packageId,
                        $claimToken,
                        $createdUuid !== '' ? $createdUuid : null,
                        $errorMessage,
                        $claimErr
                    );
                } else {
                    $claimOk = releaseGibTrendyolInvoiceClaim($dbConfig, $packageId, $claimToken, $claimErr);
                }
                if (!$claimOk) {
                    $creationUnknown = true;
                    $errorMessage .= ' Claim sonucu da guvenle kaydedilemedi: ' . ($claimErr ?? '?');
                }
            }

            if ($creationUnknown) {
                $unknownCreationCount++;
            }

            $failureFields = ['error_message' => $errorMessage];
            if ($createdUuid !== '') {
                // Dis tarafta taslak olusmus olabilir; UUID'yi asla kaybetme ve
                // otomatik yeniden createDraft yerine manuel incelemeye birak.
                $failureFields['invoice_uuid'] = $createdUuid;
            }
            $failureState = $creationUnknown ? 'creation_unknown' : 'failed';
            $fromState = $orderPersisted ? 'invoice_created' : 'creating_invoice';
            if (!automationTransitionOrderIfState(
                $pdo,
                $orderId,
                $fromState,
                $failureState,
                $errorMessage,
                'error',
                $failureFields
            )) {
                automationLog(
                    $pdo,
                    $orderId,
                    null,
                    null,
                    'State degistigi icin hata sonucu yazilamadi: ' . $errorMessage,
                    'error'
                );
            }
            $failedOrders[] = [
                'id' => $orderId,
                'order_no' => $order['trendyol_order_number'],
                'error' => $errorMessage,
            ];
        }
    }

    automationUpdateBatch($pdo, $batchId, [
        'failed_count' => count($failedOrders),
        'error_message' => $unknownCreationCount > 0
            ? "{$unknownCreationCount} taslak olusturma sonucu belirsiz; GIB manuel kontrolu ve otomatik yeniden kesim yasagi devam ediyor."
            : null,
    ]);

    if (!$uuids) {
        if ($unknownCreationCount > 0) {
            $definiteFailureCount = max(0, count($failedOrders) - $unknownCreationCount);
            $failMsg = "{$unknownCreationCount} siparişin taslak oluşturma sonucu belirsiz; "
                . 'GİB Portalı manuel kontrol edilmeden otomatik yeniden deneme yapılmayacak.';
            if ($definiteFailureCount > 0) {
                $failMsg .= " Ayrıca {$definiteFailureCount} sipariş kesin olarak başarısız oldu.";
            }
        } elseif ($skippedByState > 0 && !$failedOrders) {
            $failMsg = "İşlenecek sipariş kalmadı ({$skippedByState} sipariş state nedeniyle atlandı).";
        } else {
            $failMsg = 'Hiçbir taslak oluşturulamadı.';
        }
        automationTransitionBatch($pdo, $batchId, 'creating_invoices', 'failed', $failMsg, 'error');
        automationNotifyBatchFailure($autoCfg, $batch, $failMsg);
        return false;
    }

    if (!automationTransitionBatchIfState(
        $pdo,
        $batchId,
        'creating_invoices',
        'invoices_created',
        count($uuids) . ' taslak hazır.'
    )) {
        automationNotifyBatchFailure($autoCfg, $batch, 'Batch state beklenmedik sekilde degisti; SMS baslatilmadi.');
        return false;
    }

    // SMS başlat
    try {
        $oid = $gib->startSmsVerification();
        if (!$oid) {
            throw new RuntimeException('SMS başlatma başarısız (operationId boş).');
        }
        automationUpdateBatch($pdo, $batchId, [
            'sms_operation_id' => (string) $oid,
            'sms_attempts' => 0,
        ]);
        automationTransitionBatch($pdo, $batchId, 'invoices_created', 'waiting_sms_code', 'OID: ' . $oid);

        // Telegram: SMS bekliyor
        $okCount = count($uuids);
        $failCount = count($failedOrders);
        $msg = "📲 <b>SMS gönderildi</b>\n";
        $msg .= "Batch #{$batchId} — {$okCount} taslak hazır";
        if ($failCount > 0) {
            $msg .= " ({$failCount} başarısız)";
        }
        if ($unknownCreationCount > 0) {
            $msg .= "\n⚠️ <b>{$unknownCreationCount} siparişin taslak sonucu belirsiz.</b> "
                . 'GİB portalını manuel kontrol edin; bu siparişler otomatik yeniden kesilmeyecek.';
        }
        $msg .= "\n\n<i>Telefonuna gelen 6 karakterli kodu (harf/rakam) buraya yaz veya Dashboard'dan gir.</i>";
        // Multi-chat: tüm yetkili chat'lere yayınla. Edit etmek yerine yeni mesaj
        // gönderiyoruz çünkü chat başına ayrı message_id var, edit tracking karmaşık.
        $err2 = null;
        telegramBroadcastMessage($autoCfg['bot_token'], $autoCfg['chat_id'], $msg, null, $err2);
        return true;
    } catch (Throwable $e) {
        automationTransitionBatch($pdo, $batchId, 'invoices_created', 'failed', $e->getMessage(), 'error');
        automationNotifyBatchFailure($autoCfg, $batch, $e->getMessage());
        return false;
    }
}

/**
 * SMS kodu girildi: imzala → her order için download + Trendyol upload.
 */
function automationProcessSmsCodeBatch(PDO $pdo, array $dbConfig, array $config, array $autoCfg, int $batchId, string $smsCode): bool
{
    $batch = automationFindBatchById($pdo, $batchId);
    if (!$batch || $batch['state'] !== 'waiting_sms_code') {
        return false;
    }
    $oid = (string) ($batch['sms_operation_id'] ?? '');
    if ($oid === '') {
        automationTransitionBatch($pdo, $batchId, 'waiting_sms_code', 'failed', 'OperationId yok.', 'error');
        automationNotifyBatchFailure($autoCfg, $batch, 'OperationId yok.');
        return false;
    }

    $smsAttempts = ((int) $batch['sms_attempts']) + 1;
    automationUpdateBatch($pdo, $batchId, ['sms_attempts' => $smsAttempts]);

    // Bu batch'teki orders'tan invoice_created state'inde olanları al (createDraft başarılı olanlar)
    $stmt = $pdo->prepare('SELECT * FROM automation_orders WHERE batch_id = :bid AND state = "invoice_created" AND invoice_uuid IS NOT NULL');
    $stmt->execute([':bid' => $batchId]);
    $orders = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

    if (!$orders) {
        automationTransitionBatch($pdo, $batchId, 'waiting_sms_code', 'failed', 'İmzalanacak taslak yok.', 'error');
        automationNotifyBatchFailure($autoCfg, $batch, 'İmzalanacak taslak yok.');
        return false;
    }

    $uuids = array_map(static fn($o) => (string) $o['invoice_uuid'], $orders);

    $gib = automationGetGib($config);
    if (!$gib) {
        $err = automationGetGibCache()['error'] ?? 'GİB bağlantı hatası';
        automationTransitionBatch($pdo, $batchId, 'waiting_sms_code', 'failed', $err, 'error');
        automationNotifyBatchFailure($autoCfg, $batch, $err);
        return false;
    }

    $remoteSigningConfirmed = false;
    try {
        if (!$gib->completeSmsVerification($smsCode, $oid, $uuids)) {
            throw new RuntimeException('İmzalama false döndü (kod yanlış veya süresi geçti olabilir).');
        }
        $remoteSigningConfirmed = true;
        // mlevent kuyruğunda imzalı işaretle
        $qErr = null;
        markGibTrendyolQueueSigned($dbConfig, $uuids, $qErr);
        $verifySignedError = null;
        if (!areGibTrendyolQueueRowsSigned($dbConfig, $uuids, $verifySignedError)) {
            $signedWarning = 'GIB imzayi dogruladi ancak yerel kuyruk signed kaydi tam dogrulanamadi: '
                . ($verifySignedError ?? $qErr ?? 'eksik kuyruk satiri');
            try {
                automationLogBatch(
                    $pdo,
                    $batchId,
                    'waiting_sms_code',
                    'waiting_sms_code',
                    $signedWarning,
                    'warning'
                );
            } catch (Throwable $logError) {
                error_log($signedWarning . ' / log: ' . $logError->getMessage());
            }
        }
        automationTransitionBatch($pdo, $batchId, 'waiting_sms_code', 'sms_completed', count($uuids) . ' fatura imzalandı.');
    } catch (Throwable $e) {
        if ($remoteSigningConfirmed) {
            // Never ask for the same SMS code again after GIB explicitly
            // confirmed signing. Preserve a delivery-only state if possible.
            try {
                automationTransitionBatch(
                    $pdo,
                    $batchId,
                    'waiting_sms_code',
                    'sms_completed',
                    'GIB imzasi tamamlandi; yerel kayit uyarisi: ' . $e->getMessage(),
                    'warning'
                );
            } catch (Throwable $persistError) {
                error_log('remote GIB signing confirmed but local state persistence failed: ' . $persistError->getMessage());
            }
            automationNotifyBatchFailure(
                $autoCfg,
                $batch,
                'GIB imzayi onayladi; yerel kayit/tasima asamasi tamamlanamadi. SMS kodunu tekrar girmeyin: '
                    . $e->getMessage()
            );
            return false;
        }
        // Yanlış/eski kod tek denemede batch'i öldürmesin: limit dolana kadar
        // waiting_sms_code'da kal, kullanıcı doğru kodu tekrar yazabilsin.
        // Ağ hatası (BadResponseException) "yanlış kod" değildir: GİB isteği almış
        // ve imzalamış olabilir — kullanıcıyı körlemesine tekrar denemeye itme.
        $isTransport = $e instanceof BadResponseException;
        $maxSmsAttempts = 3;
        if ($smsAttempts < $maxSmsAttempts) {
            automationLogBatch($pdo, $batchId, 'waiting_sms_code', 'waiting_sms_code',
                "İmzalama denemesi {$smsAttempts}/{$maxSmsAttempts} başarısız"
                    . ($isTransport ? ' (bağlantı hatası)' : '') . ': ' . $e->getMessage(), 'warning');
            $nErr = null;
            $tgMsg = $isTransport
                ? "⚠️ <b>GİB'e ulaşılamadı</b> (deneme {$smsAttempts}/{$maxSmsAttempts})\n"
                    . htmlspecialchars($e->getMessage())
                    . "\n\n<i>Faturalar GİB'de imzalanmış OLABİLİR. Kodu tekrar yazmadan önce Dashboard'dan/GİB portalından taslak durumunu kontrol et.</i>"
                : "⚠️ <b>Kod kabul edilmedi</b> (deneme {$smsAttempts}/{$maxSmsAttempts})\n"
                    . htmlspecialchars($e->getMessage())
                    . "\n\n<i>Doğru 6 karakterli kodu tekrar yazabilirsin.</i>";
            telegramBroadcastMessage($autoCfg['bot_token'], $autoCfg['chat_id'], $tgMsg, null, $nErr);
            return false;
        }
        automationTransitionBatch($pdo, $batchId, 'waiting_sms_code', 'failed',
            $e->getMessage() . " ({$smsAttempts} deneme tüketildi)", 'error');
        automationNotifyBatchFailure($autoCfg, $batch, $e->getMessage()
            . ($isTransport ? ' — Bağlantı hatasıydı; faturalar GİB tarafında imzalanmış olabilir, portaldan kontrol et.' : ''));
        return false;
    }

    // Delivery loop: her order için download + Trendyol upload (failure tolerant)
    automationTransitionBatch($pdo, $batchId, 'sms_completed', 'delivering', 'PDF indirilip Trendyola yükleniyor.');

    $pdfDir = __DIR__ . '/../../downloads/gib_pdfs';
    if (!is_dir($pdfDir) && !@mkdir($pdfDir, 0775, true) && !is_dir($pdfDir)) {
        automationTransitionBatch($pdo, $batchId, 'delivering', 'failed', 'PDF dizini oluşturulamadı.', 'error');
        automationNotifyBatchFailure($autoCfg, $batch, 'PDF dizini oluşturulamadı.');
        return false;
    }

    $okCount = 0;
    $failCount = 0;
    foreach ($orders as $order) {
        try {
            automationDeliverOrder($pdo, $dbConfig, $config, $gib, $order);
            $okCount++;
        } catch (Throwable $e) {
            automationUpdateOrder($pdo, (int) $order['id'], ['error_message' => $e->getMessage()]);
            automationTransitionOrder($pdo, (int) $order['id'], $order['state'], 'failed', $e->getMessage(), 'error');
            $failCount++;
        }
    }

    automationUpdateBatch($pdo, $batchId, [
        'success_count' => $okCount,
        'failed_count' => (int) $batch['failed_count'] + $failCount,
    ]);
    automationTransitionBatch($pdo, $batchId, 'delivering', 'verified', "{$okCount} başarılı, {$failCount} hatalı.");

    // Final summary
    $msg = "✅ <b>Batch #{$batchId} tamamlandı</b>\n";
    $msg .= "Başarılı: {$okCount}\n";
    if ($failCount > 0 || ($batch['failed_count'] ?? 0) > 0) {
        $totalFail = $failCount + (int) ($batch['failed_count'] ?? 0);
        $msg .= "Hatalı: {$totalFail} <i>(detay için Dashboard)</i>";
    }
    $unknownStmt = $pdo->prepare(
        'SELECT COUNT(*) FROM automation_orders WHERE batch_id = :bid AND state = "creation_unknown"'
    );
    $unknownStmt->execute([':bid' => $batchId]);
    $remainingUnknown = (int) $unknownStmt->fetchColumn();
    if ($remainingUnknown > 0) {
        $msg .= "\n⚠️ <b>{$remainingUnknown} taslak sonucu belirsiz:</b> GİB manuel kontrolü gerekli; yeniden kesmeyin.";
    }
    $err = null;
    telegramBroadcastMessage($autoCfg['bot_token'], $autoCfg['chat_id'], $msg, null, $err);
    return true;
}

/**
 * Tek siparişin teslimatı: GİB'den ZIP indir → PDF çıkar → doğrula → Trendyol'a yükle.
 * Başarıda order'ı 'verified' durumuna taşır; her hatada exception fırlatır (çağıran
 * loglayıp 'failed' durumuna çeker). Hem batch teslimat döngüsü hem dashboard'daki
 * "yeniden dene" akışı bunu kullanır.
 */
function automationDeliverOrder(PDO $pdo, array $dbConfig, array $config, Gib $gib, array $order): void
{
    $orderId = (int) $order['id'];
    $uuid = (string) $order['invoice_uuid'];
    $packageId = (int) ($order['shipment_package_id'] ?? 0);

    $pdfDir = __DIR__ . '/../../downloads/gib_pdfs';
    if (!is_dir($pdfDir) && !@mkdir($pdfDir, 0775, true) && !is_dir($pdfDir)) {
        throw new RuntimeException('PDF dizini oluşturulamadı.');
    }

    {
            // Download
            $baseName = $packageId > 0 ? (string) $packageId : $uuid;
            $zipPath = rtrim($pdfDir, "\\/") . DIRECTORY_SEPARATOR . $baseName . '.zip';
            $pdfPath = rtrim($pdfDir, "\\/") . DIRECTORY_SEPARATOR . $baseName . '.pdf';

            // PDF zaten varsa indirmeyi atla (idempotent retry — race condition koruma)
            if (is_file($pdfPath) && filesize($pdfPath) >= 1024) {
                $existingSize = filesize($pdfPath);
                $qErr = null;
                markGibTrendyolQueueResult($dbConfig, $uuid, $pdfPath, true, null, $qErr);
                automationUpdateOrder($pdo, $orderId, ['pdf_path' => $pdfPath]);
                automationTransitionOrder($pdo, $orderId, $order['state'], 'downloaded',
                    "PDF zaten mevcut ({$existingSize} byte), indirme atlandı.");
            } else {
                // Kalıntı ZIP'i temizle (önceki yarım denemeden olabilir)
                @unlink($zipPath);

                $dlErr = null;
                if (!downloadGibDocumentZip($gib, $uuid, true, $zipPath, $dlErr)) {
                    throw new RuntimeException('ZIP indirme: ' . ($dlErr ?? '?'));
                }

                // ZIP integrity check — dosya var ve boyut yeterli mi?
                if (!is_file($zipPath)) {
                    throw new RuntimeException('ZIP dosyası diske yazılamadı: ' . $zipPath);
                }
                $zipSize = filesize($zipPath);
                if ($zipSize < 100) {
                    throw new RuntimeException("ZIP çok küçük ({$zipSize} byte) — GİB hata response döndürmüş olabilir");
                }
                // Magic byte check: gerçek ZIP "PK" ile başlar
                $magic = @file_get_contents($zipPath, false, null, 0, 2);
                if ($magic !== 'PK') {
                    $head = bin2hex((string) @file_get_contents($zipPath, false, null, 0, 8));
                    throw new RuntimeException("ZIP magic byte hatalı ({$head}) — HTML/hata sayfası inmiş, boyut: {$zipSize} byte");
                }

                if (!extractPdfFromZip($zipPath, $pdfPath, $dlErr)) {
                    // ZIP'i SAKLA — debug için silme
                    throw new RuntimeException('PDF çıkarma: ' . ($dlErr ?? '?') . " (ZIP debug için saklandı: {$zipPath})");
                }
                @unlink($zipPath);

                // PDF integrity check
                if (!is_file($pdfPath) || filesize($pdfPath) < 100) {
                    $pSz = is_file($pdfPath) ? filesize($pdfPath) : 0;
                    throw new RuntimeException("PDF oluşturuldu ama çok küçük ({$pSz} byte) — render hatası olabilir");
                }

                $qErr = null;
                markGibTrendyolQueueResult($dbConfig, $uuid, $pdfPath, true, null, $qErr);
                automationUpdateOrder($pdo, $orderId, ['pdf_path' => $pdfPath]);
                automationTransitionOrder($pdo, $orderId, $order['state'], 'downloaded', 'PDF indirildi: ' . filesize($pdfPath) . ' byte');
            }

            // Trendyol upload — manuel akıştaki validation adımlarını uygula
            if ($packageId <= 0) {
                throw new RuntimeException('shipmentPackageId yok.');
            }
            // 1) Boyut kontrolü (Trendyol 10MB sınırlı)
            $size = (int) (filesize($pdfPath) ?: 0);
            if ($size <= 0) {
                throw new RuntimeException('PDF boş veya okunamıyor.');
            }
            if ($size > 10 * 1024 * 1024) {
                throw new RuntimeException('PDF 10MB sınırını aşıyor (' . $size . ' byte).');
            }
            // 2) MIME finfo kontrolü
            $finfo = new finfo(FILEINFO_MIME_TYPE);
            $detectedMime = $finfo->file($pdfPath) ?: 'application/octet-stream';
            if ($detectedMime !== 'application/pdf') {
                throw new RuntimeException('PDF değil (' . $detectedMime . '): ' . basename($pdfPath));
            }
            // 3) Trendyol'a yükle
            $upErr = null;
            $response = uploadTrendyolSellerInvoiceFile(
                $config,
                (string) $packageId,
                $pdfPath,
                'application/pdf',
                basename($pdfPath),
                null,
                null,
                $upErr
            );
            if (!$response) {
                throw new RuntimeException('Trendyol yükleme: ' . ($upErr ?? '?'));
            }
            // 4) Yerel marker kaydet — Trendyol UI delay'inde 'uninvoiced' filter bunu kullanır
            $localErr = null;
            upsertTrendyolInvoiceUpload(
                $dbConfig,
                $packageId,
                (string) ($config['trendyol']['baseUrl'] ?? ''),
                basename($pdfPath),
                $response,
                $localErr
            );
            automationTransitionOrder($pdo, $orderId, 'downloaded', 'verified',
                'Trendyola yüklendi.' . ($localErr ? ' (yerel kayıt uyarısı: ' . $localErr . ')' : ''));
    }
}

/** Recalculate a batch summary after an unknown GIB draft is adopted. */
function automationRefreshBatchAfterReconciliation(PDO $pdo, int $batchId): void
{
    if ($batchId <= 0) return;
    $batch = automationFindBatchById($pdo, $batchId);
    if (!$batch) return;

    $stmt = $pdo->prepare('SELECT state, COUNT(*) AS c FROM automation_orders
        WHERE batch_id = :batch_id GROUP BY state');
    $stmt->execute([':batch_id' => $batchId]);
    $counts = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
        $counts[(string) $row['state']] = (int) $row['c'];
    }

    $successCount = (int) ($counts['verified'] ?? 0);
    $unknownCount = (int) ($counts['creation_unknown'] ?? 0);
    $failedCount = (int) ($counts['failed'] ?? 0) + $unknownCount;
    $signableCount = (int) ($counts['invoice_created'] ?? 0);
    $terminalCount = $successCount
        + (int) ($counts['failed'] ?? 0)
        + (int) ($counts['rejected'] ?? 0);
    $orderCount = array_sum($counts);
    $currentState = (string) ($batch['state'] ?? 'failed');
    $nextState = $currentState;
    $errorMessage = null;

    if ($unknownCount > 0) {
        $errorMessage = "{$unknownCount} taslak sonucu halen belirsiz; yeniden kesim kilidi devam ediyor.";
    } elseif ($signableCount > 0) {
        if ($currentState === 'verified') $nextState = 'failed';
        $errorMessage = "{$signableCount} uzlastirilmis taslak imza bekliyor; yeni SMS isteyin.";
    } elseif ($orderCount > 0 && $terminalCount === $orderCount && $successCount > 0) {
        $nextState = 'verified';
        if ($failedCount > 0) {
            $errorMessage = "{$successCount} basarili, {$failedCount} hatali.";
        }
    } elseif ($failedCount > 0) {
        $errorMessage = "{$failedCount} siparis basarisiz.";
    }

    automationUpdateBatch($pdo, $batchId, [
        'state' => $nextState,
        'success_count' => $successCount,
        'failed_count' => $failedCount,
        'error_message' => $errorMessage,
    ]);
    if (!hash_equals($currentState, $nextState)) {
        automationLogBatch(
            $pdo,
            $batchId,
            $currentState,
            $nextState,
            'GIB taslak uzlastirmasi sonrasi batch ozeti yenilendi.'
        );
    }
}

/**
 * Resolve one creation_unknown order using read-only GIB evidence, then bind
 * claim + queue + automation state atomically. Signed invoices resume delivery.
 *
 * @return array{uuid:string,signed:bool,status:string,matchStrength:string,delivered:bool,deliveryError:?string}
 */
function automationReconcileUnknownOrder(
    PDO $pdo,
    array $dbConfig,
    array $config,
    int $orderId,
    ?string $knownUuid = null,
    bool $deliverSigned = true
): array {
    $order = automationFindOrderById($pdo, $orderId);
    if (!$order) {
        throw new RuntimeException('Uzlastirilacak otomasyon siparisi bulunamadi.');
    }
    if ((string) ($order['state'] ?? '') !== 'creation_unknown'
        || trim((string) ($order['invoice_uuid'] ?? '')) !== '') {
        throw new RuntimeException(
            'Yalniz UUID bulunmayan creation_unknown siparisler uzlastirilabilir (mevcut durum: '
            . (string) ($order['state'] ?? '?') . ').'
        );
    }

    $packageId = (int) ($order['shipment_package_id'] ?? 0);
    $orderNumber = trim((string) ($order['trendyol_order_number'] ?? ''));
    if ($packageId <= 0 || $orderNumber === '') {
        throw new RuntimeException('Otomasyon siparisinin paket veya siparis numarasi eksik.');
    }
    $rawJson = (string) ($order['order_data_json'] ?? '');
    $orderData = $rawJson !== '' ? json_decode($rawJson, true) : null;
    if (!is_array($orderData)) {
        throw new RuntimeException('Uzlastirma icin saklanan Trendyol siparis verisi okunamadi.');
    }

    $invoiceArr = automationBuildInvoiceArrayFromOrder($orderData);
    if (!automationIsValidVknTckn($invoiceArr['vknTckn'] ?? '')) {
        throw new RuntimeException('Uzlastirma icin alici VKN/TCKN bilgisi eksik veya gecersiz.');
    }
    if (empty($invoiceArr['malHizmetListe'])) {
        throw new RuntimeException('Uzlastirma icin fatura urun satiri bulunamadi.');
    }
    $model = InvoiceModel::new($invoiceArr);
    automationAssertInvoiceIntegrity($orderData, $order, $model);

    $claimStmt = $pdo->prepare('SELECT claim_token, status, uuid
        FROM gib_trendyol_invoice_claims WHERE shipment_package_id = ? LIMIT 1');
    $claimStmt->execute([$packageId]);
    $claim = $claimStmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($claim)) {
        throw new RuntimeException('Uzlastirilabilir paket claim kaydi bulunamadi.');
    }
    if ((string) ($claim['status'] ?? '') !== 'uncertain'
        || trim((string) ($claim['uuid'] ?? '')) !== '') {
        throw new RuntimeException('Paket claim durumu gecikmeli UUID uzlastirmasina uygun degil.');
    }
    $claimToken = strtolower(trim((string) ($claim['claim_token'] ?? '')));

    $gib = automationGetGib($config);
    if (!$gib) {
        throw new RuntimeException(automationGetGibCache()['error'] ?? 'GIB baglantisi kurulamadi.');
    }

    $knownUuid = strtolower(trim((string) $knownUuid));
    if ($knownUuid !== '' && !\Ramsey\Uuid\Uuid::isValid($knownUuid)) {
        throw new RuntimeException('Girilen GIB ETTN/UUID degeri gecersiz.');
    }
    $inspection = $knownUuid !== ''
        // An operator-supplied exact UUID may use the same bounded fallback as
        // the existing manual reconciliation flow when GIB omits order number.
        // Automatic discovery still requires a strong order-number match.
        ? $gib->inspectInvoiceDraftForPayload($knownUuid, $model, true)
        : $gib->findInvoiceDraftForPayload($model, false);

    $bindError = null;
    if (!reconcileGibTrendyolAutomationOrderWithPdo(
        $pdo,
        $orderId,
        $packageId,
        $claimToken,
        (string) $inspection['uuid'],
        $orderNumber,
        (string) $invoiceArr['vknTckn'],
        count($invoiceArr['malHizmetListe']),
        (bool) $inspection['signed'],
        $bindError
    )) {
        throw new RuntimeException('Otomasyon paket-UUID uzlastirmasi basarisiz: ' . ($bindError ?? '?'));
    }

    $boundState = (bool) $inspection['signed'] ? 'sms_completed' : 'invoice_created';
    try {
        automationLog(
            $pdo,
            $orderId,
            'creation_unknown',
            $boundState,
            'GIB taslagi salt-okunur kanitla uzlastirildi. UUID: ' . (string) $inspection['uuid']
                . ', eslesme: ' . (string) $inspection['matchStrength']
        );
    } catch (Throwable $logError) {
        error_log('automation reconciliation log failed: ' . $logError->getMessage());
    }

    $delivered = false;
    $deliveryError = null;
    if ((bool) $inspection['signed'] && $deliverSigned) {
        $boundOrder = automationFindOrderById($pdo, $orderId);
        if (!is_array($boundOrder)) {
            $deliveryError = 'Uzlastirilan siparis teslimat icin yeniden okunamadi.';
            automationTransitionOrderIfState(
                $pdo,
                $orderId,
                $boundState,
                'failed',
                'Uzlastirma sonrasi teslimat: ' . $deliveryError,
                'error',
                ['error_message' => $deliveryError]
            );
        } else {
            try {
                automationDeliverOrder($pdo, $dbConfig, $config, $gib, $boundOrder);
                $delivered = true;
            } catch (Throwable $e) {
                $deliveryError = $e->getMessage();
                $latest = automationFindOrderById($pdo, $orderId);
                $latestState = is_array($latest) ? (string) ($latest['state'] ?? $boundState) : $boundState;
                automationUpdateOrder($pdo, $orderId, ['error_message' => $deliveryError]);
                if ($latestState !== 'failed') {
                    automationTransitionOrderIfState(
                        $pdo,
                        $orderId,
                        $latestState,
                        'failed',
                        'Uzlastirma sonrasi teslimat: ' . $deliveryError,
                        'error',
                        ['error_message' => $deliveryError]
                    );
                }
            }
        }
    }

    automationRefreshBatchAfterReconciliation($pdo, (int) ($order['batch_id'] ?? 0));
    return [
        'uuid' => (string) $inspection['uuid'],
        'signed' => (bool) $inspection['signed'],
        'status' => (string) $inspection['status'],
        'matchStrength' => (string) $inspection['matchStrength'],
        'delivered' => $delivered,
        'deliveryError' => $deliveryError,
    ];
}

/**
 * Best-effort delayed recovery for a few unknown drafts per order-polling turn.
 * A failure never creates, updates, signs or deletes a remote GIB document.
 *
 * @return array{reconciled:int,pending:int,errors:list<string>}
 */
function automationReconcileUnknownOrders(
    PDO $pdo,
    array $dbConfig,
    array $config,
    int $limit = 3,
    ?callable $log = null
): array {
    $limit = max(1, min(10, $limit));
    $stmt = $pdo->query("SELECT id FROM automation_orders
        WHERE state = 'creation_unknown' AND (invoice_uuid IS NULL OR invoice_uuid = '')
        ORDER BY updated_at ASC, id ASC LIMIT {$limit}");
    $rows = $stmt ? ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: []) : [];
    $result = ['reconciled' => 0, 'pending' => 0, 'errors' => []];
    foreach ($rows as $row) {
        $orderId = (int) ($row['id'] ?? 0);
        if ($orderId <= 0) continue;
        try {
            $inspection = automationReconcileUnknownOrder($pdo, $dbConfig, $config, $orderId);
            $result['reconciled']++;
            if ($log) {
                $log('Belirsiz siparis #' . $orderId . ' GIB UUID ile otomatik uzlastirildi: '
                    . $inspection['uuid']);
            }
        } catch (Throwable $e) {
            $result['pending']++;
            $result['errors'][] = 'Siparis #' . $orderId . ': ' . $e->getMessage();
            if ($log) $log('Belirsiz siparis #' . $orderId . ' henuz uzlastirilamadi: ' . $e->getMessage());
        }
    }
    return $result;
}

/**
 * Restart SMS for existing unsigned drafts without creating duplicate invoices.
 * The caller must hold the automation lock.
 */
function automationRestartSmsForBatch(PDO $pdo, array $dbConfig, array $config, array $autoCfg, int $batchId, ?string &$error = null): bool
{
    $batch = automationFindBatchById($pdo, $batchId);
    if (!$batch) {
        $error = 'Batch bulunamadı.';
        return false;
    }
    if (!in_array($batch['state'], ['waiting_sms_code', 'failed'], true)) {
        $error = 'Bu batch için SMS yeniden başlatılamaz (durum: ' . $batch['state'] . ').';
        return false;
    }

    // İmzalanmayı bekleyen taslak (createDraft başarılı, henüz imzasız) var mı?
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM automation_orders
        WHERE batch_id = :bid AND state = "invoice_created" AND invoice_uuid IS NOT NULL');
    $stmt->execute([':bid' => $batchId]);
    $draftCount = (int) $stmt->fetchColumn();
    if ($draftCount === 0) {
        $error = 'Bu batch\'te imzalanmayı bekleyen taslak yok (taslaklar hiç oluşmamış veya zaten işlenmiş).';
        return false;
    }

    $gib = automationGetGib($config);
    if (!$gib) {
        $error = automationGetGibCache()['error'] ?? 'GİB bağlantısı kurulamadı.';
        return false;
    }

    try {
        $oid = $gib->startSmsVerification();
        if (!$oid) {
            throw new RuntimeException('SMS başlatılamadı (operationId boş — GİB hesabında kayıtlı telefon olmayabilir).');
        }
        automationUpdateBatch($pdo, $batchId, [
            'sms_operation_id' => (string) $oid,
            'sms_attempts' => 0,
            'error_message' => null,
        ]);
        automationTransitionBatch($pdo, $batchId, $batch['state'], 'waiting_sms_code',
            "SMS yeniden başlatıldı ({$draftCount} taslak). OID: " . $oid);
        $nErr = null;
        telegramBroadcastMessage((string) ($autoCfg['bot_token'] ?? ''), (string) ($autoCfg['chat_id'] ?? ''),
            "📲 <b>Yeni SMS gönderildi</b>\nBatch #{$batchId} — {$draftCount} taslak imza bekliyor.\n\n"
                . "<i>Telefonuna gelen 6 karakterli kodu buraya yaz veya Dashboard'dan gir.</i>", null, $nErr);
        return true;
    } catch (Throwable $e) {
        $error = $e->getMessage();
        return false;
    }
}

/**
 * Sıkışan batch kurtarma: süreç ortada ölürse (kill/çökme/elektrik) batch ara
 * state'te sonsuza dek kalıyordu ve kullanıcıya hiçbir bildirim gitmiyordu.
 *
 * SADECE kilit altında çağrılmalı: kilidi biz tuttuğumuz için bu state'lerde
 * "hâlâ çalışan" başka bir işlem olamaz — eski updated_at = ölü süreç kalıntısı.
 * (Canlı uzun bir koşu kilidi tuttuğundan bu fonksiyon o sırada zaten çalışamaz.)
 */
function automationRecoverStuckBatches(PDO $pdo, array $autoCfg, ?callable $log = null): void
{
    $rules = [
        // state => [eşik dakika, açıklama]
        'creating_invoices' => [15, 'Taslak oluşturma yarıda kalmış (süreç ölmüş olabilir).'],
        'sms_completed'     => [15, 'İmza sonrası teslimat hiç başlamamış.'],
        'delivering'        => [15, 'Teslimat yarıda kalmış (süreç ölmüş olabilir).'],
        'waiting_sms_code'  => [60, 'SMS kodu girilmedi; kod çoktan geçersiz.'],
    ];
    foreach ($rules as $state => [$minutes, $reason]) {
        $stmt = $pdo->prepare('SELECT * FROM automation_batches WHERE state = :st AND (updated_at IS NULL OR updated_at < :cutoff)');
        $stmt->execute([
            ':st' => $state,
            ':cutoff' => (new DateTimeImmutable("-{$minutes} minutes"))->format('Y-m-d H:i:s'),
        ]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $batch) {
            $batchId = (int) $batch['id'];
            $msg = $reason . ' GİB portalında imzasız taslak kalmış olabilir — Dashboard ve GİB üzerinden kontrol et.';
            automationTransitionBatch($pdo, $batchId, $state, 'failed', 'Otomatik kurtarma: ' . $msg, 'error');
            if ($state === 'creating_invoices') {
                // Worker, createDraft'in hemen oncesinde veya hemen sonrasinda
                // olmus olabilir. UUID bilinmeden otomatik retry cift fatura
                // uretebileceginden bu siparisler normal failed/retry akisina girmez.
                $orderStmt = $pdo->prepare(
                    'SELECT id FROM automation_orders WHERE batch_id = :bid AND state = "creating_invoice"'
                );
                $orderStmt->execute([':bid' => $batchId]);
                foreach ($orderStmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $stuckOrder) {
                    automationTransitionOrderIfState(
                        $pdo,
                        (int) $stuckOrder['id'],
                        'creating_invoice',
                        'creation_unknown',
                        'Taslak olusturma sirasinda surec kesildi; GIB portalinda manuel kontrol edilmeden yeniden denenemez.',
                        'error',
                        ['error_message' => 'Taslak olusturma sonucu belirsiz; GIB portali manuel kontrol edilmeli.']
                    );
                }
            }
            automationNotifyBatchFailure($autoCfg, $batch, $msg);
            if ($log) {
                $log("Batch #{$batchId} '{$state}' durumunda sıkışmıştı → failed (otomatik kurtarma).");
            }
        }
    }
}

function automationNotifyBatchFailure(array $autoCfg, array $batch, string $reason): void
{
    if (empty($autoCfg['bot_token']) || empty($autoCfg['chat_id'])) return;
    $msg = "⚠️ <b>Batch #{$batch['id']} hatası</b>\n";
    $msg .= "Sebep: " . htmlspecialchars($reason) . "\n\n";
    $msg .= "<i>Dashboard'dan manuel müdahale yapabilirsin.</i>";
    $err = null;
    telegramBroadcastMessage($autoCfg['bot_token'], $autoCfg['chat_id'], $msg, null, $err);
}
