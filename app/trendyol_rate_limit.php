<?php

declare(strict_types=1);

/**
 * Trendyol order-read limits changed on 8 June 2026. The lowest seller tier is
 * 30 requests/minute, so 2.1 seconds leaves a small safety margin.
 */
const TRENDYOL_CLASSIC_ORDER_INTERVAL_MS = 2100;
const TRENDYOL_STREAM_ORDER_INTERVAL_MS = 5000;
const TRENDYOL_RATE_LIMIT_MAX_WAIT_MS = 70000;

function trendyolNormalizeUserAgent(string $sellerId, mixed $candidate): string
{
    $sellerId = trim($sellerId);
    $candidate = is_scalar($candidate) ? trim((string) $candidate) : '';
    if ($sellerId === '') {
        return '';
    }
    $prefix = $sellerId . ' - ';
    if ($sellerId !== '' && str_starts_with($candidate, $prefix)) {
        $integratorName = substr($candidate, strlen($prefix));
        if (preg_match('/^[A-Za-z0-9]{1,30}$/', $integratorName) === 1) {
            return $candidate;
        }
    }
    return $prefix . 'SelfIntegration';
}

function trendyolRateLimitBucketKey(string $baseUrl, string $sellerId, string $serviceGroup = 'shipment-packages-read'): string
{
    $host = strtolower((string) (parse_url($baseUrl, PHP_URL_HOST) ?: trim($baseUrl)));
    return hash('sha256', $host . "\0" . trim($sellerId) . "\0" . trim($serviceGroup));
}

/**
 * @return array{waitMs:int,nextAllowedAtMs:int}
 */
function trendyolRateLimitDecision(
    int $nowMs,
    int $nextAllowedAtMs,
    int $blockedUntilMs,
    int $intervalMs
): array {
    $eligibleAtMs = max(0, $nextAllowedAtMs, $blockedUntilMs);
    if ($eligibleAtMs > $nowMs) {
        return [
            'waitMs' => $eligibleAtMs - $nowMs,
            'nextAllowedAtMs' => $eligibleAtMs,
        ];
    }

    return [
        'waitMs' => 0,
        'nextAllowedAtMs' => $nowMs + max(1, $intervalMs),
    ];
}

/**
 * Parse Retry-After as either delta-seconds or an HTTP date.
 */
function trendyolParseRetryAfterMs(?string $value, ?int $nowMs = null): ?int
{
    $value = trim((string) $value);
    if ($value === '') {
        return null;
    }

    if (preg_match('/^\d+$/', $value) === 1) {
        return min(86400000, max(0, (int) $value * 1000));
    }

    $retryAt = strtotime($value);
    if ($retryAt === false) {
        return null;
    }

    $nowMs ??= (int) floor(microtime(true) * 1000);
    return min(86400000, max(0, ($retryAt * 1000) - $nowMs));
}

function trendyolFallback429DelayMs(int $attempt, ?int $jitterMs = null): int
{
    $attempt = max(1, min(4, $attempt));
    $baseMs = min(300000, 60000 * (2 ** ($attempt - 1)));
    $jitterMs ??= random_int(250, 1250);
    return min(301250, $baseMs + max(0, $jitterMs));
}

function trendyolTransientRetryDelayMs(int $attempt, ?int $jitterMs = null): int
{
    $attempt = max(1, min(4, $attempt));
    $baseMs = min(10000, 1000 * (2 ** ($attempt - 1)));
    $jitterMs ??= random_int(100, 500);
    return $baseMs + max(0, $jitterMs);
}

function trendyolSleepMilliseconds(int $milliseconds): void
{
    $milliseconds = max(0, $milliseconds);
    if ($milliseconds === 0) {
        return;
    }

    $seconds = intdiv($milliseconds, 1000);
    $remainderMs = $milliseconds % 1000;
    if ($seconds > 0) {
        sleep($seconds);
    }
    if ($remainderMs > 0) {
        usleep($remainderMs * 1000);
    }
}

/**
 * Acquire one process-safe permit without keeping a DB lock open while waiting.
 *
 * @param callable|null $clock   fn(): int, epoch milliseconds
 * @param callable|null $sleeper fn(int $milliseconds): void
 */
function trendyolAcquireApiPermit(
    PDO $pdo,
    string $bucketKey,
    string $sellerId,
    string $baseHost,
    string $serviceGroup,
    int $intervalMs,
    ?string &$error = null,
    ?callable $clock = null,
    ?callable $sleeper = null,
    int $maxWaitMs = TRENDYOL_RATE_LIMIT_MAX_WAIT_MS
): bool {
    $error = null;
    $clock ??= static fn (): int => (int) floor(microtime(true) * 1000);
    $sleeper ??= static function (int $milliseconds): void {
        trendyolSleepMilliseconds($milliseconds);
    };
    $deadlineMs = $clock() + max(1000, $maxWaitMs);

    while (true) {
        try {
            // Create the bucket in autocommit mode. Doing INSERT IGNORE and then
            // SELECT ... FOR UPDATE in one transaction can cause lock-upgrade
            // deadlocks when several workers initialize the same bucket.
            $insert = $pdo->prepare('INSERT IGNORE INTO trendyol_api_rate_limits
                (bucket_key, seller_id, base_host, service_group, next_allowed_at_ms,
                 blocked_until_ms, consecutive_429, updated_at)
                VALUES (:bucket, :seller, :host, :service, 0, 0, 0, :updated_at)');
            $insert->execute([
                ':bucket' => $bucketKey,
                ':seller' => $sellerId,
                ':host' => $baseHost,
                ':service' => $serviceGroup,
                ':updated_at' => (new DateTimeImmutable())->format('Y-m-d H:i:s.u'),
            ]);

            $pdo->beginTransaction();
            $select = $pdo->prepare('SELECT next_allowed_at_ms, blocked_until_ms,
                    CAST(UNIX_TIMESTAMP(CURRENT_TIMESTAMP(3)) * 1000 AS UNSIGNED) AS db_now_ms
                FROM trendyol_api_rate_limits WHERE bucket_key = :bucket FOR UPDATE');
            $select->execute([':bucket' => $bucketKey]);
            $state = $select->fetch(PDO::FETCH_ASSOC);
            if (!is_array($state)) {
                throw new RuntimeException('Trendyol rate-limit kaydı okunamadı.');
            }

            $nowMs = (int) ($state['db_now_ms'] ?? $clock());
            $decision = trendyolRateLimitDecision(
                $nowMs,
                (int) ($state['next_allowed_at_ms'] ?? 0),
                (int) ($state['blocked_until_ms'] ?? 0),
                $intervalMs
            );

            if ($decision['waitMs'] === 0) {
                $update = $pdo->prepare('UPDATE trendyol_api_rate_limits
                    SET next_allowed_at_ms = :next_allowed, updated_at = :updated_at
                    WHERE bucket_key = :bucket');
                $update->execute([
                    ':next_allowed' => $decision['nextAllowedAtMs'],
                    ':updated_at' => (new DateTimeImmutable())->format('Y-m-d H:i:s.u'),
                    ':bucket' => $bucketKey,
                ]);
                $pdo->commit();
                return true;
            }

            $pdo->commit();
            $remainingMs = $deadlineMs - $clock();
            if ($remainingMs <= 0 || $decision['waitMs'] > $remainingMs) {
                $error = 'Trendyol istek kotası bekleme sırası ' . (int) ceil($decision['waitMs'] / 1000)
                    . ' saniye; güvenli bekleme bütçesi aşıldı.';
                return false;
            }
            $sleeper($decision['waitMs']);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = 'Trendyol ortak rate limiter kullanılamadı: ' . $e->getMessage();
            return false;
        }
    }
}

/**
 * Publish a 429 cooldown so cron, UI and other PHP workers stop together.
 */
function trendyolRegisterApi429(
    PDO $pdo,
    string $bucketKey,
    string $sellerId,
    string $baseHost,
    string $serviceGroup,
    int $cooldownMs,
    ?string &$error = null
): int {
    $error = null;
    $cooldownMs = max(1000, $cooldownMs);
    try {
        $stmt = $pdo->prepare('INSERT INTO trendyol_api_rate_limits
            (bucket_key, seller_id, base_host, service_group, next_allowed_at_ms,
             blocked_until_ms, consecutive_429, updated_at)
            VALUES (:bucket, :seller, :host, :service, 0,
                    CAST(UNIX_TIMESTAMP(CURRENT_TIMESTAMP(3)) * 1000 AS UNSIGNED) + :cooldown_ms,
                    1, :updated_at)
            ON DUPLICATE KEY UPDATE
                blocked_until_ms = GREATEST(blocked_until_ms, VALUES(blocked_until_ms)),
                consecutive_429 = consecutive_429 + 1,
                updated_at = VALUES(updated_at)');
        $stmt->execute([
            ':bucket' => $bucketKey,
            ':seller' => $sellerId,
            ':host' => $baseHost,
            ':service' => $serviceGroup,
            ':cooldown_ms' => $cooldownMs,
            ':updated_at' => (new DateTimeImmutable())->format('Y-m-d H:i:s.u'),
        ]);
        $read = $pdo->prepare('SELECT consecutive_429 FROM trendyol_api_rate_limits WHERE bucket_key = :bucket');
        $read->execute([':bucket' => $bucketKey]);
        return max(1, (int) $read->fetchColumn());
    } catch (Throwable $e) {
        $error = 'Trendyol 429 bekleme durumu kaydedilemedi: ' . $e->getMessage();
        return 0;
    }
}

function trendyolGetConsecutive429(PDO $pdo, string $bucketKey): int
{
    try {
        $stmt = $pdo->prepare('SELECT consecutive_429 FROM trendyol_api_rate_limits WHERE bucket_key = :bucket');
        $stmt->execute([':bucket' => $bucketKey]);
        return max(0, (int) $stmt->fetchColumn());
    } catch (Throwable) {
        return 0;
    }
}

function trendyolRegisterApiSuccess(PDO $pdo, string $bucketKey): void
{
    try {
        $stmt = $pdo->prepare('UPDATE trendyol_api_rate_limits
            SET consecutive_429 = 0, updated_at = :updated_at WHERE bucket_key = :bucket');
        $stmt->execute([
            ':updated_at' => (new DateTimeImmutable())->format('Y-m-d H:i:s.u'),
            ':bucket' => $bucketKey,
        ]);
    } catch (Throwable) {
        // The successful API response remains usable; the next permit still fails closed if DB is unhealthy.
    }
}
