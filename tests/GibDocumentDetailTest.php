<?php

declare(strict_types=1);

use Mlevent\Fatura\Enums\DocumentType;
use Mlevent\Fatura\Exceptions\ApiException;
use Mlevent\Fatura\Gib;
use PHPUnit\Framework\TestCase;

final class GibDocumentDetailProbe extends Gib
{
    /** @var list<array{0:string,1:string}> */
    public array $seenPaths = [];

    /** @var list<array<string,mixed>|ApiException> */
    public array $outcomes = [];

    protected function fetchDocument(array $requestPath, string $uuid): array
    {
        $this->seenPaths[] = $requestPath;
        $outcome = array_shift($this->outcomes);
        if ($outcome instanceof ApiException) {
            throw $outcome;
        }
        return is_array($outcome) ? $outcome : [];
    }
}

final class GibDocumentDetailTest extends TestCase
{
    private const UUID = '05c5d8d1-6d86-4ac6-80e0-943255bd6d33';

    public function testInvoiceDetailUsesBasicInvoiceRouteFirst(): void
    {
        $gib = new GibDocumentDetailProbe(DocumentType::Invoice);
        $gib->outcomes = [['belgeNumarasi' => 'GIB2026000001254']];

        $document = $gib->getDocument(self::UUID);

        $this->assertSame([
            ['EARSIV_PORTAL_FATURA_GETIR', 'RG_BASITFATURA'],
        ], $gib->seenPaths);
        $this->assertSame(self::UUID, $document['ettn']);
    }

    public function testInvoiceDetailFallsBackToLegacyReadOnlyRoute(): void
    {
        $gib = new GibDocumentDetailProbe(DocumentType::Invoice);
        $gib->outcomes = [
            new ApiException('primary route failed'),
            ['ettn' => self::UUID, 'belgeNumarasi' => 'GIB2026000001254'],
        ];

        $document = $gib->getDocument(self::UUID);

        $this->assertSame('GIB2026000001254', $document['belgeNumarasi']);
        $this->assertSame([
            ['EARSIV_PORTAL_FATURA_GETIR', 'RG_BASITFATURA'],
            ['EARSIV_PORTAL_FATURA_GETIR', 'RG_TASLAKLAR'],
        ], $gib->seenPaths);
    }

    public function testInvoiceDetailFallsBackWhenPrimaryReturnsEmptyData(): void
    {
        $gib = new GibDocumentDetailProbe(DocumentType::Invoice);
        $gib->outcomes = [
            [],
            ['belgeNumarasi' => 'GIB2026000001254'],
        ];

        $document = $gib->getDocument(self::UUID);

        $this->assertSame('GIB2026000001254', $document['belgeNumarasi']);
        $this->assertSame([
            ['EARSIV_PORTAL_FATURA_GETIR', 'RG_BASITFATURA'],
            ['EARSIV_PORTAL_FATURA_GETIR', 'RG_TASLAKLAR'],
        ], $gib->seenPaths);
    }

    public function testBothInvoiceRoutesFailWithPrimaryProviderError(): void
    {
        $primary = new ApiException(
            'İstek başarısız oldu.',
            ['token' => 'must-not-be-exposed'],
            ['data' => ['hata' => 'Düzenlenmek üzere fatura getirilemedi. Hata kodu: 2-1109']]
        );
        $gib = new GibDocumentDetailProbe(DocumentType::Invoice);
        $gib->outcomes = [$primary, new ApiException('legacy detail error')];

        try {
            $gib->getDocument(self::UUID);
            self::fail('ApiException bekleniyordu.');
        } catch (ApiException $e) {
            $this->assertSame(
                'İstek başarısız oldu. GİB belge düzenleme detayını döndürmedi. Hata kodu: 2-1109.',
                $e->getMessage()
            );
            $this->assertStringNotContainsString('must-not-be-exposed', $e->getMessage());
            $this->assertSame($primary->getResponse(), $e->getResponse());
        }

        $this->assertCount(2, $gib->seenPaths);
    }

    public function testNonInvoiceDocumentKeepsItsSingleTypedRoute(): void
    {
        $gib = new GibDocumentDetailProbe(DocumentType::ProducerReceipt);
        $gib->outcomes = [['uuid' => self::UUID]];

        $gib->getDocument(self::UUID);

        $this->assertSame([
            ['EARSIV_PORTAL_MUSTAHSIL_GETIR', 'RG_MUSTAHSIL'],
        ], $gib->seenPaths);
    }

    public function testDocumentDetailNeverExposesRawProviderError(): void
    {
        $primary = new ApiException(
            'İstek başarısız oldu.',
            null,
            ['data' => ['hata' => 'payload={"token":"secret","sifre2":"123456","parola":"abc","tel":"555-123456"}']]
        );
        $gib = new GibDocumentDetailProbe(DocumentType::Invoice);
        $gib->outcomes = [$primary, new ApiException('legacy detail error')];

        try {
            $gib->getDocument(self::UUID);
            self::fail('ApiException bekleniyordu.');
        } catch (ApiException $e) {
            $this->assertSame(
                'İstek başarısız oldu. GİB belge düzenleme detayını döndürmedi.',
                $e->getMessage()
            );
            $this->assertStringNotContainsString('secret', $e->getMessage());
            $this->assertStringNotContainsString('123456', $e->getMessage());
            $this->assertStringNotContainsString('555-123456', $e->getMessage());
        }
    }
}
