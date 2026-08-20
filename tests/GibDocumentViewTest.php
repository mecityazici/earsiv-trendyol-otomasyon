<?php

declare(strict_types=1);

use Mlevent\Fatura\Exceptions\ApiException;
use Mlevent\Fatura\Exceptions\BadResponseException;
use Mlevent\Fatura\Gib;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/app/gib_document_view.php';

final class GibDocumentViewProbe extends Gib
{
    public mixed $detailOutcome = [];
    public mixed $htmlOutcome = '<html>ok</html>';
    /** @var list<array{method:string,uuid:string,signed?:bool}> */
    public array $calls = [];

    public function getDocument(string $uuid): array
    {
        $this->calls[] = ['method' => 'detail', 'uuid' => $uuid];
        if ($this->detailOutcome instanceof Throwable) {
            throw $this->detailOutcome;
        }
        return $this->detailOutcome;
    }

    public function getHtml(string $uuid, bool $signed = true): mixed
    {
        $this->calls[] = ['method' => 'html', 'uuid' => $uuid, 'signed' => $signed];
        if ($this->htmlOutcome instanceof Throwable) {
            throw $this->htmlOutcome;
        }
        return $this->htmlOutcome;
    }
}

final class GibDocumentViewTest extends TestCase
{
    private const UUID = '05c5d8d1-6d86-4ac6-80e0-943255bd6d33';

    public function testStructuredDetailSuccessDoesNotFetchHtml(): void
    {
        $gib = new GibDocumentViewProbe();
        $gib->detailOutcome = ['ettn' => self::UUID, 'belgeNumarasi' => 'GIB1'];

        $view = fetchGibDocumentView($gib, self::UUID, '0');

        $this->assertSame('json', $view['format']);
        $this->assertFalse($view['fallback']);
        $this->assertSame('GIB1', $view['data']['belgeNumarasi']);
        $this->assertSame([['method' => 'detail', 'uuid' => self::UUID]], $gib->calls);
    }

    public function testApiFailureFallsBackToHtmlWithExactApprovalState(): void
    {
        foreach ([['0', false], ['1', true]] as [$input, $expectedSigned]) {
            $gib = new GibDocumentViewProbe();
            $gib->detailOutcome = new ApiException(
                'İstek başarısız oldu. GİB belge düzenleme detayını döndürmedi. Hata kodu: 2-1109.'
            );
            $gib->htmlOutcome = '<html>read only</html>';

            $view = fetchGibDocumentView($gib, self::UUID, $input);

            $this->assertSame('html', $view['format']);
            $this->assertTrue($view['fallback']);
            $this->assertSame('<html>read only</html>', $view['data']);
            $this->assertSame('2-1109', $view['detailErrorCode']);
            $this->assertSame($expectedSigned, $gib->calls[1]['signed']);
        }
    }

    public function testTransportFailureDoesNotTriggerFallback(): void
    {
        $failure = new BadResponseException('network failure');
        $gib = new GibDocumentViewProbe();
        $gib->detailOutcome = $failure;

        try {
            fetchGibDocumentView($gib, self::UUID, '0');
            self::fail('BadResponseException bekleniyordu.');
        } catch (BadResponseException $e) {
            $this->assertSame($failure, $e);
        }

        $this->assertCount(1, $gib->calls);
    }

    public function testFallbackFailurePreservesSafeDetailException(): void
    {
        $detailFailure = new ApiException('safe detail failure');
        $gib = new GibDocumentViewProbe();
        $gib->detailOutcome = $detailFailure;
        $gib->htmlOutcome = new ApiException('provider-secret-must-not-leak');

        try {
            fetchGibDocumentView($gib, self::UUID, '0');
            self::fail('ApiException bekleniyordu.');
        } catch (ApiException $e) {
            $this->assertSame($detailFailure, $e);
            $this->assertStringNotContainsString('provider-secret', $e->getMessage());
        }
    }

    public function testEmptyHtmlPreservesDetailException(): void
    {
        $detailFailure = new ApiException('safe detail failure');
        $gib = new GibDocumentViewProbe();
        $gib->detailOutcome = $detailFailure;
        $gib->htmlOutcome = '   ';

        try {
            fetchGibDocumentView($gib, self::UUID, '1');
            self::fail('ApiException bekleniyordu.');
        } catch (ApiException $e) {
            $this->assertSame($detailFailure, $e);
        }
    }

    public function testInvalidApprovalStateIsRejectedBeforeAnyRemoteCall(): void
    {
        foreach (['', '2', null, []] as $invalid) {
            $gib = new GibDocumentViewProbe();
            try {
                fetchGibDocumentView($gib, self::UUID, $invalid);
                self::fail('InvalidArgumentException bekleniyordu.');
            } catch (InvalidArgumentException $e) {
                $this->assertSame('Onay durumu seçilmelidir.', $e->getMessage());
            }
            $this->assertSame([], $gib->calls);
        }
    }

    public function testHtmlResultRendererEscapesTextareaBreakout(): void
    {
        $message = 'Salt okunur görünüm';
        $messageType = 'warning';
        $result = '</textarea><script>alert(1)</script>';
        $resultTitle = 'Belge Görünümü (salt okunur)';
        $resultFormat = 'html';

        ob_start();
        include dirname(__DIR__) . '/views/partials/messages.php';
        $output = (string) ob_get_clean();

        $this->assertStringContainsString('&lt;/textarea&gt;&lt;script&gt;', $output);
        $this->assertStringNotContainsString('</textarea><script>', $output);
    }
}
