<?php
declare(strict_types=1);

require_once __DIR__ . '/../trendyol_rate_limit.php';

/**
 * Pure Trendyol helpers used by the polling cron.
 *
 * Keeping these helpers free of bootstrap/DB side effects makes the compatibility
 * rules testable without connecting to either Trendyol or the production database.
 */

/**
 * Trendyol's dated order endpoint accepts at most a 14-day interval.
 */
function automationClampTrendyolLookbackDays(mixed $days): int
{
    return max(1, min(14, (int) $days));
}

function automationIsValidVknTckn(mixed $value): bool
{
    if (!is_string($value) && !is_int($value)) return false;
    $normalized = preg_replace('/\s+/u', '', trim((string) $value)) ?? '';
    return preg_match('/^(?:[0-9]{10}|[0-9]{11})$/', $normalized) === 1;
}

/**
 * Resolve the first populated Trendyol recipient identity without allowing an
 * empty invoiceAddress.taxNumber to mask the order-level TCKN. A populated but
 * malformed higher-priority value fails closed instead of silently switching
 * to a different identity.
 */
function automationTrendyolRecipientIdentity(array $order): string
{
    $address = is_array($order['invoiceAddress'] ?? null) ? $order['invoiceAddress'] : [];
    $candidates = [
        $address['taxNumber'] ?? null,
        $order['taxNumber'] ?? null,
        $order['identityNumber'] ?? null,
        $order['tcIdentityNumber'] ?? null,
    ];
    foreach ($candidates as $candidate) {
        if ($candidate === null) continue;
        if (!is_string($candidate) && !is_int($candidate)) return '';
        $normalized = preg_replace('/\s+/u', '', trim((string) $candidate)) ?? '';
        if ($normalized === '') continue;
        return automationIsValidVknTckn($normalized) ? $normalized : '';
    }
    return '';
}

/** @return list<string> */
function trendyolPackageStatusAllowlist(): array
{
    return [
        'Awaiting',
        'Created',
        'Picking',
        'Invoiced',
        'Shipped',
        'Cancelled',
        'Delivered',
        'UnDelivered',
        'Returned',
        'UnSupplied',
        'AtCollectionPoint',
        'UnPacked',
    ];
}

/** @return list<string> */
function trendyolDefaultUninvoicedStatuses(): array
{
    // Awaiting packages are not ready for processing; Invoiced is intentionally excluded.
    return [
        'Created',
        'Picking',
        'Shipped',
        'Cancelled',
        'Delivered',
        'UnDelivered',
        'Returned',
        'UnSupplied',
        'AtCollectionPoint',
        'UnPacked',
    ];
}

/**
 * @return list<string>
 */
function trendyolNormalizePackageStatuses(mixed $statuses, bool $onlyUninvoiced = false): array
{
    if (!is_array($statuses)) {
        $statuses = explode(',', (string) $statuses);
    }
    $allowed = array_fill_keys(trendyolPackageStatusAllowlist(), true);
    $normalized = [];
    foreach ($statuses as $status) {
        $status = trim((string) $status);
        if ($status === '' || !isset($allowed[$status])) {
            continue;
        }
        if ($onlyUninvoiced && in_array($status, ['Awaiting', 'Invoiced'], true)) {
            continue;
        }
        $normalized[$status] = true;
    }
    $result = array_keys($normalized);
    if ($onlyUninvoiced && $result === []) {
        return trendyolDefaultUninvoicedStatuses();
    }
    return $result;
}

/** @return list<string> */
function automationNormalizeTrendyolInvoiceStatuses(mixed $statuses): array
{
    if (!is_array($statuses)) {
        $statuses = explode(',', (string) $statuses);
    }
    $allowed = ['Delivered' => true, 'Shipped' => true, 'Picking' => true, 'Created' => true];
    $normalized = [];
    foreach ($statuses as $status) {
        $status = trim((string) $status);
        if (isset($allowed[$status])) {
            $normalized[$status] = true;
        }
    }
    return $normalized === [] ? ['Delivered'] : array_keys($normalized);
}

function automationShouldRetryTrendyolFetchError(?string $error): bool
{
    if (preg_match('/\bHTTP\s+(\d{3})\b/i', (string) $error, $matches) !== 1) {
        return true;
    }
    return in_array((int) $matches[1], [408, 425, 500, 502, 503, 504], true);
}

function trendyolIsAwaitingStatus(mixed $status): bool
{
    return strcasecmp(trim((string) $status), 'Awaiting') === 0;
}

function trendyolClassicResultWindowReached(array $response): bool
{
    $totalPages = max(0, (int) ($response['totalPages'] ?? 0));
    $totalElements = max(0, (int) ($response['totalElements'] ?? 0));
    return $totalPages > 50 || $totalElements >= 10000;
}

/**
 * Apply filters that the cursor stream does not expose at package level.
 *
 * @return list<array<string,mixed>>
 */
function trendyolFilterStreamPackages(array $orders, array $filters): array
{
    $statuses = trendyolNormalizePackageStatuses($filters['status'] ?? []);
    $statusSet = array_fill_keys($statuses, true);
    $orderNumber = trim((string) ($filters['orderNumber'] ?? ''));
    $supplierId = trim((string) ($filters['supplierId'] ?? ''));

    $packageIdsRaw = $filters['shipmentPackageIds'] ?? [];
    if (!is_array($packageIdsRaw)) {
        $packageIdsRaw = preg_split('/[\s,]+/', trim((string) $packageIdsRaw)) ?: [];
    }
    $packageIdSet = [];
    foreach ($packageIdsRaw as $packageId) {
        if (!is_scalar($packageId)) {
            continue;
        }
        $packageId = trim((string) $packageId);
        if ($packageId !== '') {
            $packageIdSet[$packageId] = true;
        }
    }

    $filtered = [];
    foreach ($orders as $order) {
        if (!is_array($order)) {
            continue;
        }
        $status = trim((string) ($order['shipmentPackageStatus'] ?? $order['status'] ?? ''));
        if ($statusSet !== [] && !isset($statusSet[$status])) {
            continue;
        }
        if ($orderNumber !== '' && trim((string) ($order['orderNumber'] ?? '')) !== $orderNumber) {
            continue;
        }
        if ($supplierId !== '' && trim((string) ($order['supplierId'] ?? '')) !== $supplierId) {
            continue;
        }
        $packageId = trim((string) ($order['shipmentPackageId'] ?? $order['id'] ?? ''));
        if ($packageIdSet !== [] && !isset($packageIdSet[$packageId])) {
            continue;
        }
        $filtered[] = $order;
    }
    return $filtered;
}

/**
 * Return the first finite, non-negative numeric field in the requested order.
 */
function automationTrendyolNumericField(array $source, array $fields): ?float
{
    foreach ($fields as $field) {
        if (!array_key_exists($field, $source) || $source[$field] === '' || $source[$field] === null) {
            continue;
        }
        if (!is_int($source[$field]) && !is_float($source[$field]) && !is_string($source[$field])) {
            continue;
        }
        if (!is_numeric($source[$field])) {
            continue;
        }
        $value = (float) $source[$field];
        if (is_finite($value) && $value >= 0) {
            return $value;
        }
    }
    return null;
}

/**
 * Resolve a shipment package total from both the current (2026) and legacy API
 * response shapes. Current package fields always win when they contain a positive
 * amount. Line totals are used only when package-level totals are absent/zero.
 */
function automationTrendyolOrderTotal(array $order): float
{
    $packageTotal = null;
    foreach (['packageTotalPrice', 'packageGrossAmount', 'grossAmount', 'totalPrice'] as $field) {
        $candidate = automationTrendyolNumericField($order, [$field]);
        if ($candidate === null) {
            continue;
        }
        $packageTotal ??= $candidate;
        if ($candidate > 0) {
            $packageTotal = $candidate;
            break;
        }
    }
    if ($packageTotal !== null && $packageTotal > 0) {
        return $packageTotal;
    }

    $lines = $order['lines'] ?? [];
    if (!is_array($lines)) {
        return $packageTotal ?? 0.0;
    }

    $sum = 0.0;
    foreach ($lines as $line) {
        if (!is_array($line)) {
            continue;
        }

        $quantity = automationTrendyolNumericField($line, ['quantity']) ?? 1.0;
        $lineUnit = automationTrendyolNumericField($line, ['lineUnitPrice']);
        if ($lineUnit !== null) {
            $sum += $lineUnit * $quantity;
            continue;
        }

        // Trendyol defines lineGrossAmount as a unit gross price, not an extended
        // line total; quantity must therefore be applied here too.
        $lineGross = automationTrendyolNumericField($line, ['lineGrossAmount']);
        if ($lineGross !== null) {
            $sum += $lineGross * $quantity;
            continue;
        }

        // Legacy responses used amount as an extended amount and price as a unit price.
        $legacyAmount = automationTrendyolNumericField($line, ['amount']);
        if ($legacyAmount !== null) {
            $sum += $legacyAmount;
            continue;
        }
        $legacyUnit = automationTrendyolNumericField($line, ['price']);
        if ($legacyUnit !== null) {
            $sum += $legacyUnit * $quantity;
        }
    }

    return $sum > 0 ? $sum : ($packageTotal ?? 0.0);
}

/**
 * Unknown/zero totals must never pass a positive auto-approval threshold.
 */
function automationTrendyolAmountIsAutoApprovable(float $amount, float $limit): bool
{
    return is_finite($amount) && is_finite($limit) && $amount > 0 && $limit > 0 && $amount < $limit;
}

/**
 * Fetch every page of the Trendyol order response before any order is persisted.
 *
 * - caps traversal to prevent an unbounded loop on malformed metadata;
 * - retries only transient failures (central HTTP policy owns 429 retries);
 * - rejects a repeated non-empty page (API ignoring the page parameter);
 * - throttles page requests and retry attempts;
 * - de-duplicates packages across page boundaries.
 *
 * The returned array intentionally resembles a regular Trendyol response so the
 * caller can keep using the existing content handling.
 */
function automationFetchTrendyolOrderPages(
    array $params,
    array $config,
    ?string &$error = null,
    ?callable $fetcher = null,
    ?callable $throttle = null,
    int $maxPages = 100,
    int $maxAttemptsPerPage = 1,
    ?array $dbConfig = null
): ?array {
    $error = null;
    $fetcher ??= static function (array $pageParams, array $runtimeConfig, ?string &$pageError) use ($dbConfig): ?array {
        return fetchTrendyolOrders($pageParams, $runtimeConfig, $pageError, $dbConfig);
    };
    $throttle ??= static function (int $microseconds): void {
        usleep($microseconds);
    };
    $maxPages = max(1, min(500, $maxPages));
    $maxAttemptsPerPage = max(1, min(5, $maxAttemptsPerPage));

    $page = max(0, (int) ($params['page'] ?? 0));
    $firstPage = $page;
    $orders = [];
    $seenPackageIds = [];
    $seenFingerprints = [];
    $duplicatesSkipped = 0;
    $pagesFetched = 0;

    while (true) {
        if (($page - $firstPage) >= $maxPages) {
            $error = "Trendyol sayfalama guvenlik sinirina ulasti ({$maxPages} sayfa).";
            return null;
        }

        $pageParams = $params;
        $pageParams['page'] = $page;
        $response = null;
        $pageError = null;
        $attemptsMade = 0;
        for ($attempt = 1; $attempt <= $maxAttemptsPerPage; $attempt++) {
            $attemptsMade = $attempt;
            $pageError = null;
            $candidate = $fetcher($pageParams, $config, $pageError);
            if (is_array($candidate)) {
                $response = $candidate;
                break;
            }
            if ($attempt < $maxAttemptsPerPage && automationShouldRetryTrendyolFetchError($pageError)) {
                $throttle(TRENDYOL_CLASSIC_ORDER_INTERVAL_MS * 1000 * $attempt);
                continue;
            }
            break;
        }
        if (!is_array($response)) {
            $detail = trim((string) $pageError);
            $error = "Trendyol sayfa {$page} {$attemptsMade} denemede alinamadi"
                . ($detail !== '' ? ': ' . $detail : '.');
            return null;
        }

        $content = $response['content'] ?? $response['data'] ?? [];
        if (!is_array($content)) {
            $error = "Trendyol sayfa {$page} gecersiz content alani dondurdu.";
            return null;
        }
        $pagesFetched++;

        if ($content !== []) {
            $fingerprint = hash('sha256', serialize($content));
            if (isset($seenFingerprints[$fingerprint])) {
                $error = "Trendyol sayfa {$page} daha once alinan bir sayfayi tekrar dondurdu.";
                return null;
            }
            $seenFingerprints[$fingerprint] = true;
        }

        foreach ($content as $order) {
            if (!is_array($order)) {
                continue;
            }
            $packageId = trim((string) ($order['shipmentPackageId'] ?? ''));
            if ($packageId !== '') {
                if (isset($seenPackageIds[$packageId])) {
                    $duplicatesSkipped++;
                    continue;
                }
                $seenPackageIds[$packageId] = true;
            }
            $orders[] = $order;
        }

        $totalPages = null;
        if (array_key_exists('totalPages', $response) && is_numeric($response['totalPages'])) {
            $totalPages = max(0, (int) $response['totalPages']);
            if ($totalPages > $maxPages) {
                $error = "Trendyol {$totalPages} sayfa bildirdi; guvenlik siniri {$maxPages}.";
                return null;
            }
        }

        $hasLastFlag = array_key_exists('last', $response);
        $isLast = $hasLastFlag
            ? filter_var($response['last'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)
            : null;

        $moreByCount = $totalPages !== null && ($page + 1) < $totalPages;
        $moreByLastFlag = $totalPages === null && $hasLastFlag && $isLast === false;
        $hasMore = ($isLast !== true) && ($moreByCount || $moreByLastFlag);
        if (!$hasMore) {
            break;
        }
        if ($content === []) {
            $error = "Trendyol sayfa {$page} bos oldugu halde sonraki sayfa oldugunu bildirdi.";
            return null;
        }

        // Classic endpoint safety floor: lowest current seller tier is 30 requests/minute.
        $throttle(TRENDYOL_CLASSIC_ORDER_INTERVAL_MS * 1000);
        $page++;
    }

    return [
        'content' => $orders,
        'pagesFetched' => $pagesFetched,
        'duplicatesSkipped' => $duplicatesSkipped,
    ];
}

/**
 * Traverse Trendyol's cursor-based shipment package stream.
 * Filters remain byte-for-byte stable after the first request; only nextCursor changes.
 */
function automationFetchTrendyolOrderStream(
    array $params,
    array $config,
    ?string &$error = null,
    ?callable $fetcher = null,
    ?callable $throttle = null,
    int $maxRequests = 0,
    ?array $dbConfig = null
): ?array {
    $error = null;
    $fetcher ??= static function (array $streamParams, array $runtimeConfig, ?string &$streamError) use ($dbConfig): ?array {
        return fetchTrendyolOrderStream($streamParams, $runtimeConfig, $streamError, $dbConfig);
    };
    $throttle ??= static function (int $microseconds): void {
        usleep($microseconds);
    };
    // Zero means follow the valid cursor chain until hasMore=false. Cursor
    // uniqueness below is the loop guard; an arbitrary page cap would starve
    // high-volume sellers by discarding every partial traversal.
    $maxRequests = max(0, $maxRequests);

    $baseParams = $params;
    $cursorValue = $baseParams['nextCursor'] ?? null;
    if ($cursorValue !== null && !is_string($cursorValue)) {
        $error = 'Trendyol stream cursor değeri string olmalıdır.';
        return null;
    }
    $cursor = $cursorValue ?? '';
    unset($baseParams['nextCursor']);
    $baseParams['size'] = max(1, min(200, (int) ($baseParams['size'] ?? 200)));

    $orders = [];
    $seenPackageIds = [];
    $seenCursors = $cursor !== '' ? [$cursor => true] : [];
    $duplicatesSkipped = 0;
    $requestsFetched = 0;

    while (true) {
        if ($maxRequests > 0 && $requestsFetched >= $maxRequests) {
            $error = "Trendyol stream güvenlik sınırına ulaştı ({$maxRequests} istek).";
            return null;
        }

        $requestParams = $baseParams;
        if ($cursor !== '') {
            $requestParams['nextCursor'] = $cursor;
        }
        $streamError = null;
        $response = $fetcher($requestParams, $config, $streamError);
        if (!is_array($response)) {
            $detail = trim((string) $streamError);
            $error = 'Trendyol stream isteği alınamadı' . ($detail !== '' ? ': ' . $detail : '.');
            return null;
        }
        $requestsFetched++;

        $content = $response['content'] ?? null;
        if (!is_array($content)) {
            $error = 'Trendyol stream geçersiz content alanı döndürdü.';
            return null;
        }
        if (!array_key_exists('hasMore', $response)) {
            $error = 'Trendyol stream hasMore alanı döndürmedi.';
            return null;
        }
        $hasMore = filter_var($response['hasMore'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($hasMore === null) {
            $error = 'Trendyol stream geçersiz hasMore alanı döndürdü.';
            return null;
        }

        foreach ($content as $order) {
            if (!is_array($order)) {
                continue;
            }
            $packageId = trim((string) ($order['shipmentPackageId'] ?? $order['id'] ?? ''));
            if ($packageId !== '') {
                if (isset($seenPackageIds[$packageId])) {
                    $duplicatesSkipped++;
                    continue;
                }
                $seenPackageIds[$packageId] = true;
            }
            $orders[] = $order;
        }

        if ($hasMore === false) {
            break;
        }
        $nextCursor = $response['nextCursor'] ?? null;
        if (!is_string($nextCursor)
            || $nextCursor === ''
            || $nextCursor === $cursor
            || isset($seenCursors[$nextCursor])) {
            $error = 'Trendyol stream devam edeceğini bildirdi ancak geçerli yeni cursor döndürmedi.';
            return null;
        }
        $seenCursors[$nextCursor] = true;
        $throttle(TRENDYOL_STREAM_ORDER_INTERVAL_MS * 1000);
        $cursor = $nextCursor;
    }

    return [
        'content' => $orders,
        'pagesFetched' => $requestsFetched,
        'streamRequests' => $requestsFetched,
        'duplicatesSkipped' => $duplicatesSkipped,
    ];
}
