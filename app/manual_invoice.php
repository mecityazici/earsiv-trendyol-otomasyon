<?php

declare(strict_types=1);

/** @return array{route: 'e_archive'|'e_invoice'|'manual_review', reason: string} */
function manualTrendyolInvoiceRoute(array $order): array
{
    $address = is_array($order['invoiceAddress'] ?? null) ? $order['invoiceAddress'] : [];
    $markerPresent = array_key_exists('eInvoiceAvailable', $address);
    $eInvoice = $markerPresent
        ? manualInvoiceNullableBoolean($address['eInvoiceAvailable'])
        : null;
    $commercial = array_key_exists('commercial', $order)
        ? manualInvoiceNullableBoolean($order['commercial'])
        : null;
    $addressTaxNumber = preg_replace(
        '/\s+/u',
        '',
        trim((string) ($address['taxNumber'] ?? ''))
    ) ?? '';
    $orderTaxNumber = preg_replace(
        '/\s+/u',
        '',
        trim((string) ($order['taxNumber'] ?? ''))
    ) ?? '';
    $corporateSignal = trim((string) ($address['company'] ?? '')) !== ''
        || preg_match('/^[0-9]{10}$/', $addressTaxNumber) === 1
        || preg_match('/^[0-9]{10}$/', $orderTaxNumber) === 1;
    $corporate = $commercial === true || ($commercial === null && $corporateSignal);

    // Isletme tercihi: Trendyol kurumsal siparisleri, alicinin e-Fatura
    // kayit isareti ne olursa olsun dogrudan e-Arsiv Portal'a yonlendirilir.
    if ($corporate) {
        return [
            'route' => 'e_archive',
            'reason' => 'Kurumsal Trendyol siparisi dogrudan e-Arsiv olarak duzenlenecek.',
        ];
    }

    if ($eInvoice === true) {
        return [
            'route' => 'e_invoice',
            'reason' => 'Alici Trendyol tarafinda e-Fatura kayitli (eInvoiceAvailable=true).',
        ];
    }
    if ($eInvoice === false) {
        return [
            'route' => 'e_archive',
            'reason' => 'Alici Trendyol tarafinda e-Fatura kayitli degil.',
        ];
    }
    if ($markerPresent) {
        return [
            'route' => 'manual_review',
            'reason' => 'Trendyol e-Fatura kayit bilgisi mevcut fakat gecersiz; belge tipi manuel dogrulanmali.',
        ];
    }
    return [
        'route' => 'e_archive',
        'reason' => 'Bireysel/eski sipariste acik bir e-Fatura isareti yok.',
    ];
}

function manualInvoiceNullableBoolean(mixed $value): ?bool
{
    if (is_bool($value)) return $value;
    if ($value === 1 || $value === '1') return true;
    if ($value === 0 || $value === '0') return false;
    if (is_string($value)) {
        return match (strtolower(trim($value))) {
            'true', 'yes' => true,
            'false', 'no' => false,
            default => null,
        };
    }
    return null;
}

function manualInvoiceAmountsMatch(float $expected, float $actual, float $tolerance = 0.02): bool
{
    return is_finite($expected)
        && is_finite($actual)
        && is_finite($tolerance)
        && $expected > 0
        && $actual > 0
        && $tolerance >= 0
        && abs($expected - $actual) <= ($tolerance + 0.0000001);
}

/** Issue a one-use token bound to the active GIB account. */
function manualInvoiceIssueRequestToken(string $accountKey): string
{
    manualInvoiceEnsureSession();
    $accountKey = manualInvoiceValidateAccountKey($accountKey);
    $now = time();
    $requests = is_array($_SESSION['manual_invoice_requests'] ?? null)
        ? $_SESSION['manual_invoice_requests']
        : [];
    foreach ($requests as $token => $entry) {
        if (!is_array($entry)) {
            unset($requests[$token]);
            continue;
        }
        // Only unused form tokens expire. Processing/failed/completed entries
        // are duplicate-prevention evidence and must not be silently pruned.
        if (($entry['status'] ?? '') === 'issued'
            && (int) ($entry['created_at'] ?? 0) < ($now - 7200)) {
            unset($requests[$token]);
        }
    }
    $issued = array_filter(
        $requests,
        static fn (array $entry): bool => ($entry['status'] ?? '') === 'issued'
    );
    if (count($issued) >= 20) {
        uasort($issued, static fn (array $a, array $b): int =>
            (int) ($a['created_at'] ?? 0) <=> (int) ($b['created_at'] ?? 0)
        );
        foreach (array_slice(array_keys($issued), 0, count($issued) - 19) as $issuedToken) {
            unset($requests[$issuedToken]);
        }
    }
    $token = bin2hex(random_bytes(24));
    $requests[$token] = [
        'status' => 'issued',
        'created_at' => $now,
        'uuid' => null,
        'account_key' => $accountKey,
    ];
    $_SESSION['manual_invoice_requests'] = $requests;
    return $token;
}

/**
 * @return array{status: 'claimed'|'completed', uuid: string, resumed?: bool}
 */
function manualInvoiceClaimRequestToken(string $token, string $payloadHash, string $accountKey): array
{
    manualInvoiceEnsureSession();
    $accountKey = manualInvoiceValidateAccountKey($accountKey);
    $token = trim($token);
    $entry = $_SESSION['manual_invoice_requests'][$token] ?? null;
    if ($token === '' || !is_array($entry)) {
        throw new RuntimeException('Fatura istek anahtari gecersiz veya suresi dolmus; sayfayi yenileyin.');
    }
    if (!hash_equals((string) ($entry['account_key'] ?? ''), $accountKey)) {
        throw new RuntimeException('Fatura istek anahtari farkli bir GIB hesabina ait; sayfayi yenileyin.');
    }
    $payloadHash = strtolower(trim($payloadHash));
    if ($payloadHash !== '' && preg_match('/^[a-f0-9]{64}$/', $payloadHash) !== 1) {
        throw new RuntimeException('Fatura istek ozeti gecersiz.');
    }
    $status = (string) ($entry['status'] ?? '');
    if ($status === 'completed') {
        if ($payloadHash !== ''
            && !hash_equals((string) ($entry['payload_hash'] ?? ''), $payloadHash)) {
            throw new RuntimeException('Tamamlanmis fatura anahtari farkli icerikle tekrar kullanilamaz.');
        }
        if (!session_write_close()) {
            throw new RuntimeException('Tamamlanmis fatura istek kilidi oturumdan okunamadi.');
        }
        return ['status' => 'completed', 'uuid' => (string) ($entry['uuid'] ?? '')];
    }
    if ($status !== 'issued' && !in_array($status, ['processing', 'failed', 'uncertain'], true)) {
        throw new RuntimeException(
            'Bu fatura istegi daha once gonderildi veya sonucu belirsiz. Ayni formu tekrar gondermeyin.'
        );
    }
    if ($status !== 'issued') {
        if ($payloadHash === ''
            || !hash_equals((string) ($entry['payload_hash'] ?? ''), $payloadHash)) {
            throw new RuntimeException('Islenmis manuel fatura anahtari farkli icerikle kullanilamaz.');
        }
        if (!session_write_close()) {
            throw new RuntimeException('Fatura istek kilidi kalici oturumdan okunamadi.');
        }
        return ['status' => 'claimed', 'uuid' => '', 'resumed' => true];
    }
    foreach ($_SESSION['manual_invoice_requests'] as $knownToken => $knownEntry) {
        if ($knownToken === $token || !is_array($knownEntry)) continue;
        $knownAccountKey = (string) ($knownEntry['account_key'] ?? '');
        if ($knownAccountKey !== '' && !hash_equals($knownAccountKey, $accountKey)) continue;
        $knownStatus = (string) ($knownEntry['status'] ?? '');
        if (in_array($knownStatus, ['processing', 'failed', 'uncertain'], true)) {
            throw new RuntimeException(
                'Sonucu kesinlesmemis baska bir manuel fatura istegi var. GIB kontrol edilmeden yenisini gondermeyin.'
            );
        }
    }
    $_SESSION['manual_invoice_requests'][$token]['status'] = 'processing';
    $_SESSION['manual_invoice_requests'][$token]['payload_hash'] = $payloadHash;
    $_SESSION['manual_invoice_requests'][$token]['updated_at'] = time();

    // Persist the one-use claim before the external GIB mutation. Without an
    // explicit session flush, a worker crash after GIB accepted the draft could
    // leave the token as "issued" on disk and allow the same POST to run again.
    if (!session_write_close()) {
        throw new RuntimeException('Fatura istek kilidi kalici oturuma yazilamadi; GIB istegi gonderilmedi.');
    }
    return ['status' => 'claimed', 'uuid' => '', 'resumed' => false];
}

function manualInvoicePayloadHash(array $input): string
{
    $fields = [
        'tarih', 'saat', 'vknTckn', 'vergiDairesi', 'aliciUnvan', 'aliciAdi',
        'aliciSoyadi', 'adres', 'mahalleSemtIlce', 'sehir', 'ulke',
        'malHizmet', 'birimFiyat', 'miktar', 'kdvOrani', 'iskontoOrani',
    ];
    $canonical = [];
    foreach ($fields as $field) {
        $value = $input[$field] ?? null;
        if (is_array($value)) {
            $canonical[$field] = array_map(
                static fn (mixed $item): string => trim((string) $item),
                array_values($value)
            );
        } else {
            $canonical[$field] = trim((string) $value);
        }
    }
    return hash('sha256', (string) json_encode($canonical, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
}

function manualInvoiceCanonicalPayloadHash(array $invoiceData): string
{
    $normalize = function (mixed $value) use (&$normalize): mixed {
        if (is_array($value)) {
            if (array_is_list($value)) {
                return array_map($normalize, $value);
            }
            ksort($value);
            foreach ($value as $key => $item) $value[$key] = $normalize($item);
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            $number = rtrim(rtrim(number_format((float) $value, 8, '.', ''), '0'), '.');
            return $number === '-0' ? '0' : $number;
        }
        return trim((string) $value);
    };
    $canonical = $normalize($invoiceData);
    return hash('sha256', (string) json_encode($canonical, JSON_UNESCAPED_UNICODE));
}

function manualInvoiceCompleteRequestToken(string $token, string $uuid, string $accountKey): void
{
    manualInvoiceSetRequestOutcome($token, $accountKey, 'completed', $uuid, null);
}

function manualInvoiceFailRequestToken(string $token, string $message, string $accountKey): void
{
    manualInvoiceMarkUncertainRequestToken($token, $message, $accountKey);
}

function manualInvoiceMarkUncertainRequestToken(string $token, string $message, string $accountKey): void
{
    manualInvoiceSetRequestOutcome($token, $accountKey, 'uncertain', null, $message);
}

function manualInvoiceReleaseRequestToken(string $token, string $message, string $accountKey): void
{
    manualInvoiceSetRequestOutcome($token, $accountKey, 'issued', null, $message);
}

function manualInvoiceSetRequestOutcome(
    string $token,
    string $accountKey,
    string $status,
    ?string $uuid,
    ?string $message
): void {
    manualInvoiceEnsureSession();
    if ($token === '' || !isset($_SESSION['manual_invoice_requests'][$token])) return;
    $accountKey = manualInvoiceValidateAccountKey($accountKey);
    $entryAccountKey = (string) ($_SESSION['manual_invoice_requests'][$token]['account_key'] ?? '');
    if (!hash_equals($entryAccountKey, $accountKey)) {
        throw new RuntimeException('Fatura istek sonucu farkli bir GIB hesabina yazilamaz.');
    }
    $_SESSION['manual_invoice_requests'][$token] = array_merge(
        $_SESSION['manual_invoice_requests'][$token],
        [
            'status' => $status,
            'uuid' => $uuid,
            'message' => $message,
            'updated_at' => time(),
        ]
    );
}

function manualInvoiceValidateAccountKey(string $accountKey): string
{
    $accountKey = strtolower(trim($accountKey));
    if (preg_match('/^[a-f0-9]{64}$/', $accountKey) !== 1) {
        throw new RuntimeException('GIB hesap anahtari gecersiz.');
    }
    return $accountKey;
}

/**
 * Release only the browser-session bridge after its durable claim was removed
 * by a fully verified GIB draft deletion.
 */
function manualInvoiceReconcileDeletedRequestTokens(
    array $uuids,
    array $uuidRequestLinks,
    string $accountKey
): int {
    manualInvoiceEnsureSession();
    $accountKey = manualInvoiceValidateAccountKey($accountKey);
    $uuidKeys = [];
    foreach ($uuids as $uuid) {
        $uuid = strtolower(trim((string) $uuid));
        if ($uuid !== '') $uuidKeys[$uuid] = true;
    }
    $tokenKeys = [];
    foreach ($uuidRequestLinks as $token) {
        $token = strtolower(trim((string) $token));
        if ($token !== '') $tokenKeys[$token] = true;
    }

    $changed = 0;
    if (!isset($_SESSION['manual_invoice_requests'])
        || !is_array($_SESSION['manual_invoice_requests'])) {
        return 0;
    }
    foreach ($_SESSION['manual_invoice_requests'] as $token => &$entry) {
        if (!is_array($entry)
            || !hash_equals((string) ($entry['account_key'] ?? ''), $accountKey)) {
            continue;
        }
        $entryUuid = strtolower(trim((string) ($entry['uuid'] ?? '')));
        $tokenKey = strtolower(trim((string) $token));
        if (!isset($tokenKeys[$tokenKey]) && ($entryUuid === '' || !isset($uuidKeys[$entryUuid]))) {
            continue;
        }
        $entry['status'] = 'reconciled_deleted';
        $entry['message'] = 'GIB taslagi dogrulanmis olarak silindi; yeni form anahtari kullanin.';
        $entry['updated_at'] = time();
        $changed++;
    }
    unset($entry);
    return $changed;
}

function manualInvoiceEnsureSession(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        if (!session_start()) {
            throw new RuntimeException('Manuel fatura oturumu baslatilamadi.');
        }
    }
}
