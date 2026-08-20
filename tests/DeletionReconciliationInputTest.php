<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../app/bootstrap.php';

final class DeletionReconciliationInputTest extends TestCase
{
    private const UUID_A = '33333333-3333-4333-8333-333333333333';
    private const UUID_B = '44444444-4444-4444-8444-444444444444';

    public function testExplicitUnknownClaimLinksAreParsedAndNormalized(): void
    {
        $links = parseGibTrendyolDeletionPackageLinks(
            self::UUID_A . '=123456789' . PHP_EOL . self::UUID_B . ':987654321',
            [self::UUID_A, self::UUID_B]
        );

        $this->assertSame(123456789, $links[self::UUID_A]);
        $this->assertSame(987654321, $links[self::UUID_B]);
    }

    public function testPackageLinkForUuidOutsideDeleteListIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        parseGibTrendyolDeletionPackageLinks(
            self::UUID_B . '=987654321',
            [self::UUID_A]
        );
    }

    public function testSamePackageCannotBeLinkedToMultipleDeletedUuids(): void
    {
        $this->expectException(InvalidArgumentException::class);
        parseGibTrendyolDeletionPackageLinks(
            self::UUID_A . '=123456789' . PHP_EOL . self::UUID_B . '=123456789',
            [self::UUID_A, self::UUID_B]
        );
    }

    public function testManualRequestLinksAreParsedAndNormalized(): void
    {
        $token = str_repeat('a', 48);
        $links = parseGibManualDeletionRequestLinks(
            strtoupper(self::UUID_A) . ':' . strtoupper($token),
            [self::UUID_A]
        );

        $this->assertSame($token, $links[self::UUID_A]);
    }

    public function testManualRequestTokenCannotOwnMultipleDeletedUuids(): void
    {
        $token = str_repeat('b', 48);
        $this->expectException(InvalidArgumentException::class);
        parseGibManualDeletionRequestLinks(
            self::UUID_A . '=' . $token . PHP_EOL . self::UUID_B . '=' . $token,
            [self::UUID_A, self::UUID_B]
        );
    }

    public function testManualLinkOutsideDeleteListIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        parseGibManualDeletionRequestLinks(
            self::UUID_B . '=' . str_repeat('c', 48),
            [self::UUID_A]
        );
    }

    public function testManualAccountKeyUsesEffectiveGibUsernameButNotPassword(): void
    {
        $config = ['mode' => 'test', 'username' => ''];
        $first = (new \Mlevent\Fatura\Gib())->setCredentials('test-user-a', 'secret-a');
        $rotated = (new \Mlevent\Fatura\Gib())->setCredentials('test-user-a', 'secret-b');
        $second = (new \Mlevent\Fatura\Gib())->setCredentials('test-user-b', 'secret-a');

        $this->assertSame(
            gibManualInvoiceAccountKey($config, $first),
            gibManualInvoiceAccountKey($config, $rotated)
        );
        $this->assertNotSame(
            gibManualInvoiceAccountKey($config, $first),
            gibManualInvoiceAccountKey($config, $second)
        );
    }
}
