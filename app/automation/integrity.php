<?php
declare(strict_types=1);

use Mlevent\Fatura\Models\InvoiceModel;
use Mlevent\Fatura\Exceptions\DraftPreflightException;

require_once __DIR__ . '/trendyol.php';

function automationNullableBoolean(mixed $value): ?bool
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

/** @return array{route: 'e_archive'|'e_invoice'|'manual_review', reason: string} */
function automationTrendyolInvoiceRoute(array $order): array
{
    $address = is_array($order['invoiceAddress'] ?? null) ? $order['invoiceAddress'] : [];
    $markerPresent = array_key_exists('eInvoiceAvailable', $address);
    $available = $markerPresent
        ? automationNullableBoolean($address['eInvoiceAvailable'])
        : null;
    $commercial = array_key_exists('commercial', $order)
        ? automationNullableBoolean($order['commercial'])
        : null;
    // Trendyol bu alanlari kurumsal fatura icin doner. Eski payload'da
    // commercial kayip olsa bile kurumsal aliciyi bireysel varsayma.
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
        return ['route' => 'e_archive',
            'reason' => 'Kurumsal Trendyol siparisi dogrudan e-Arsiv olarak duzenlenecek.'];
    }

    if ($available === true) {
        return ['route' => 'e_invoice',
            'reason' => 'Trendyol aliciyi e-Fatura kayitli bildiriyor (eInvoiceAvailable=true).'];
    }
    if ($available === false) {
        return ['route' => 'e_archive',
            'reason' => 'Trendyol alicinin e-Fatura kayitli olmadigini bildiriyor.'];
    }
    if ($markerPresent) {
        return ['route' => 'manual_review',
            'reason' => 'Trendyol e-Fatura kayit bilgisi mevcut fakat gecersiz; belge tipi manuel dogrulanmali.'];
    }
    return ['route' => 'e_archive',
        'reason' => 'Bireysel veya eski payload; acik e-Fatura kayit isareti yok.'];
}

function automationAmountsMatch(float $expected, float $actual, float $tolerance = 0.02): bool
{
    return is_finite($expected) && is_finite($actual) && is_finite($tolerance)
        && $expected > 0 && $actual > 0 && $tolerance >= 0
        && abs($expected - $actual) <= ($tolerance + 0.0000001);
}

function automationCreationFailureIsUncertain(Throwable $error, bool $requestStarted): bool
{
    if (!$requestStarted) return false;
    // A response attached to a generic ApiException is not enough evidence:
    // malformed/empty create replies and the post-create UUID lookup may also
    // carry a response while the remote creation result is still ambiguous.
    // Once createDraft was entered, even a decoded rejection can conflict with
    // a UUID or a portal-side side effect. Only a preflight exception proves the
    // mutating request was never sent and is therefore safe to retry.
    return !($error instanceof DraftPreflightException);
}

/** Trendyol brut satirini, brut toplami kaybetmeden GIB matrah/KDV satirina cevirir. */
function automationBuildInvoiceLine(array $line): array
{
    $name = trim((string) ($line['productName'] ?? $line['merchantSku'] ?? ''));
    if ($name === '') {
        throw new RuntimeException('Trendyol fatura satirinda urun adi/SKU yok.');
    }

    $vatRaw = $line['vatRate'] ?? 18;
    if (!is_numeric($vatRaw) || !is_finite((float) $vatRaw)
        || (float) $vatRaw < 0 || (float) $vatRaw > 100) {
        throw new RuntimeException('Trendyol fatura satirinda KDV orani gecersiz.');
    }
    $vatRate = (float) $vatRaw;

    $quantityValue = automationTrendyolNumericField($line, ['quantity']);
    if (array_key_exists('quantity', $line) && ($quantityValue === null || $quantityValue <= 0)) {
        throw new RuntimeException('Trendyol fatura satirinda miktar sifir veya gecersiz.');
    }
    $quantity = $quantityValue ?? 1.0;
    $grossUnit = automationTrendyolNumericField($line, ['lineUnitPrice', 'price', 'lineGrossAmount']);
    if ($grossUnit === null) {
        $legacyTotal = automationTrendyolNumericField($line, ['amount']);
        $grossUnit = $legacyTotal !== null && $quantity > 0 ? $legacyTotal / $quantity : 0.0;
    }
    if ($grossUnit <= 0) {
        throw new RuntimeException('Trendyol fatura satirinda pozitif brut tutar yok.');
    }

    // Net birimi once 2 haneye yuvarlamak adetle buyuyen fark yaratir
    // (7 x 1,00 TL -> 6,97 TL). Matrah/KDV'yi brut satir toplamindan ayir.
    $grossTotal = round($grossUnit * $quantity, 2);
    $netTotal = $vatRate > 0 ? round($grossTotal / (1 + $vatRate / 100), 2) : $grossTotal;
    return [
        'malHizmet' => $name,
        'birimFiyat' => $quantity > 0 ? round($netTotal / $quantity, 8) : 0.0,
        'miktar' => $quantity,
        'kdvOrani' => $vatRate,
        'iskontoOrani' => 0,
        'fiyat' => $netTotal,
        'malHizmetTutari' => $netTotal,
        'kdvTutari' => round($grossTotal - $netTotal, 2),
    ];
}

/** Belge kanali ve bagimsiz uc tutar kaynagini createDraft'tan once uzlastirir. */
function automationAssertInvoiceIntegrity(
    array $orderData,
    array $storedOrder,
    InvoiceModel $model,
    float $tolerance = 0.02
): void {
    $route = automationTrendyolInvoiceRoute($orderData);
    if ($route['route'] === 'e_invoice') {
        throw new RuntimeException(
            'Belge tipi guvenlik kontrolu: Alici e-Fatura kayitli; otomasyon yalniz e-Arsiv Portal destekliyor. '
            . $route['reason']
        );
    }
    if ($route['route'] === 'manual_review') {
        throw new RuntimeException('Belge tipi guvenlik kontrolu: ' . $route['reason']);
    }

    $expectedIdentity = automationTrendyolRecipientIdentity($orderData);
    $modelIdentity = preg_replace('/\s+/u', '', trim((string) $model->vknTckn)) ?? '';
    if (!automationIsValidVknTckn($expectedIdentity)) {
        throw new RuntimeException('Alici VKN/TCKN bilgisi Trendyol kaydinda eksik veya gecersiz.');
    }
    if (!automationIsValidVknTckn($modelIdentity) || !hash_equals($expectedIdentity, $modelIdentity)) {
        throw new RuntimeException('Fatura VKN/TCKN bilgisi Trendyol alici kimligiyle eslesmiyor.');
    }

    $invoiceAddress = is_array($orderData['invoiceAddress'] ?? null) ? $orderData['invoiceAddress'] : [];
    $shipmentAddress = is_array($orderData['shipmentAddress'] ?? null) ? $orderData['shipmentAddress'] : [];
    $invoiceCountry = strtoupper(trim((string) ($invoiceAddress['countryCode'] ?? '')));
    $shipmentCountry = strtoupper(trim((string) ($shipmentAddress['countryCode'] ?? '')));
    if ($invoiceCountry !== 'TR' || $shipmentCountry !== 'TR') {
        throw new RuntimeException(sprintf(
            'Ulke guvenlik kontrolu: yalniz TR fatura ve teslimat adresleri destekleniyor (fatura=%s, teslimat=%s).',
            $invoiceCountry !== '' ? $invoiceCountry : 'eksik',
            $shipmentCountry !== '' ? $shipmentCountry : 'eksik'
        ));
    }

    $payloadCurrency = strtoupper(trim((string) ($orderData['currencyCode'] ?? '')));
    $storedCurrency = strtoupper(trim((string) ($storedOrder['currency'] ?? '')));
    if ($payloadCurrency !== 'TRY' || $storedCurrency !== 'TRY') {
        throw new RuntimeException(
            "Para birimi guvenlik kontrolu: yalniz TRY destekleniyor (payload={$payloadCurrency}, kayit={$storedCurrency})."
        );
    }

    $payloadTotal = automationTrendyolOrderTotal($orderData);
    $storedTotal = is_numeric($storedOrder['total_amount'] ?? null)
        ? (float) $storedOrder['total_amount'] : 0.0;
    $invoiceTotal = $model->getPaymentTotal();
    if (!automationAmountsMatch($payloadTotal, $storedTotal, $tolerance)) {
        throw new RuntimeException(sprintf(
            'Tutar mutabakati basarisiz: Trendyol payload %.2f TL, onaylanan DB kaydi %.2f TL (tolerans %.2f TL).',
            $payloadTotal, $storedTotal, $tolerance
        ));
    }
    if (!automationAmountsMatch($payloadTotal, $invoiceTotal, $tolerance)) {
        throw new RuntimeException(sprintf(
            'Tutar mutabakati basarisiz: Trendyol %.2f TL, olusturulacak fatura %.2f TL (tolerans %.2f TL).',
            $payloadTotal, $invoiceTotal, $tolerance
        ));
    }
}

/**
 * Poll-time, non-mutating queue decision. Never calls GIB.
 * createDraft integrity remains the safety net after Telegram approval.
 *
 * @return array{queue: 'invoiceable'|'needs_review', reason: string, route: string}
 */
function automationClassifyOrderQueue(array $orderData, ?array $storedOrder = null): array
{
    $route = automationTrendyolInvoiceRoute($orderData);
    if ($route['route'] !== 'e_archive') {
        return [
            'queue' => 'needs_review',
            'reason' => $route['reason'],
            'route' => $route['route'],
        ];
    }

    $invoiceAddress = is_array($orderData['invoiceAddress'] ?? null) ? $orderData['invoiceAddress'] : [];
    $shipmentAddress = is_array($orderData['shipmentAddress'] ?? null) ? $orderData['shipmentAddress'] : [];
    $invoiceCountry = strtoupper(trim((string) ($invoiceAddress['countryCode'] ?? 'TR'))) ?: 'TR';
    $shipmentCountry = strtoupper(trim((string) ($shipmentAddress['countryCode'] ?? 'TR'))) ?: 'TR';
    if ($invoiceCountry !== 'TR' || $shipmentCountry !== 'TR') {
        return [
            'queue' => 'needs_review',
            'reason' => sprintf(
                'Yurt disi siparis; e-Arsiv otomasyonu kesmez (fatura=%s, teslimat=%s). e-Ihracat surecini ayri yurutun.',
                $invoiceCountry,
                $shipmentCountry
            ),
            'route' => $route['route'],
        ];
    }

    $payloadCurrency = strtoupper(trim((string) ($orderData['currencyCode'] ?? 'TRY'))) ?: 'TRY';
    $storedCurrency = strtoupper(trim((string) (($storedOrder['currency'] ?? '') ?: $payloadCurrency))) ?: 'TRY';
    if ($payloadCurrency !== 'TRY' || $storedCurrency !== 'TRY') {
        return [
            'queue' => 'needs_review',
            'reason' => "Para birimi TRY degil (payload={$payloadCurrency}, kayit={$storedCurrency}); e-Arsiv otomasyonu kesmez.",
            'route' => $route['route'],
        ];
    }

    $identity = automationTrendyolRecipientIdentity($orderData);
    if (!automationIsValidVknTckn($identity)) {
        return [
            'queue' => 'needs_review',
            'reason' => 'Alici VKN/TCKN eksik veya gecersiz; e-Arsiv otomatik kesilmez.',
            'route' => $route['route'],
        ];
    }

    try {
        $lines = is_array($orderData['lines'] ?? null) ? $orderData['lines'] : [];
        $malHizmetListe = [];
        foreach ($lines as $line) {
            if (!is_array($line)) {
                continue;
            }
            $malHizmetListe[] = automationBuildInvoiceLine($line);
        }
        if ($malHizmetListe === []) {
            return [
                'queue' => 'needs_review',
                'reason' => 'Faturaya aktarilabilir urun satiri yok; e-Arsiv otomatik kesilmez.',
                'route' => $route['route'],
            ];
        }
        $model = InvoiceModel::new([
            'vknTckn' => $identity,
            'malHizmetListe' => $malHizmetListe,
        ]);
        $stored = is_array($storedOrder) ? $storedOrder : [];
        if (!isset($stored['total_amount'])) {
            $stored['total_amount'] = automationTrendyolOrderTotal($orderData);
        }
        if (!isset($stored['currency']) || trim((string) $stored['currency']) === '') {
            $stored['currency'] = $payloadCurrency;
        }
        automationAssertInvoiceIntegrity($orderData, $stored, $model);
    } catch (Throwable $e) {
        return [
            'queue' => 'needs_review',
            'reason' => 'Otomatik kesim uygun degil: ' . $e->getMessage(),
            'route' => $route['route'],
        ];
    }

    return [
        'queue' => 'invoiceable',
        'reason' => $route['reason'],
        'route' => $route['route'],
    ];
}

function automationIsTerminalReviewState(string $state): bool
{
    return in_array($state, ['verified', 'rejected', 'failed', 'postponed', 'needs_review'], true);
}
