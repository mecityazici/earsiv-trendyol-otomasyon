<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class GibDocumentListDateTest extends TestCase
{
    public function testDocumentListDefaultsUseIstanbulAwareHelper(): void
    {
        $root = dirname(__DIR__);
        $actions = (string) file_get_contents($root . '/app/actions.php');
        $page = (string) file_get_contents($root . '/pages/list_documents.php');

        foreach ([$actions, $page] as $source) {
            $this->assertStringContainsString("curdate('d/m/Y', '-30 days')", $source);
            $this->assertStringContainsString("curdate('d/m/Y')", $source);
            $this->assertStringNotContainsString("date('d/m/Y', strtotime('-30 days'))", $source);
        }
    }

    public function testCurdateIsIndependentFromPhpRuntimeTimezone(): void
    {
        $originalTimezone = date_default_timezone_get();
        date_default_timezone_set('Pacific/Honolulu');

        try {
            $istanbulNow = new DateTimeImmutable('now', new DateTimeZone('Europe/Istanbul'));
            $this->assertSame($istanbulNow->format('d/m/Y'), curdate('d/m/Y'));
            $this->assertSame(
                $istanbulNow->modify('-30 days')->format('d/m/Y'),
                curdate('d/m/Y', '-30 days')
            );
        } finally {
            date_default_timezone_set($originalTimezone);
        }
    }
}
