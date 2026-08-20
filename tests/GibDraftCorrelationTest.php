<?php

declare(strict_types=1);

use Mlevent\Fatura\Client;
use Mlevent\Fatura\Enums\DocumentType;
use Mlevent\Fatura\Exceptions\DraftCorrelationException;
use Mlevent\Fatura\Exceptions\DraftPreflightException;
use Mlevent\Fatura\Exceptions\DraftRejectedException;
use Mlevent\Fatura\Gib;
use Mlevent\Fatura\Models\InvoiceModel;
use PHPUnit\Framework\TestCase;

final class GibDraftCorrelationFake extends Gib
{
    /** @var list<array<int, array<string, mixed>>> */
    public array $summaryReads = [];
    /** @var array<string, array<string, mixed>> */
    public array $details = [];
    /** @var array<string, string> */
    public array $htmlByUuid = [];
    /** @var array<string, true> */
    public array $documentFailures = [];
    /** @var array<string, list<array<string, mixed>|Throwable>> */
    public array $detailSequences = [];
    /** @var list<array{uuid:string,signed:bool}> */
    public array $htmlCalls = [];
    public mixed $responseData = 'Fatura başarıyla oluşturuldu.';
    public int $summaryReadCount = 0;
    public int $documentReadCount = 0;
    public int $htmlReadCount = 0;
    public bool $snapshotFails = false;
    public ?int $failSummaryReadAt = null;
    public ?int $failHtmlReadAt = null;
    public array $sentPayload = [];

    protected function acquireDraftCreationLock(): mixed
    {
        return fopen('php://temp', 'w+');
    }

    protected function sendDraftCreationRequest(array $requestPath, array $data): Client
    {
        $this->sentPayload = $data;
        $reflection = new ReflectionClass(Client::class);
        $client = $reflection->newInstanceWithoutConstructor();
        $response = $reflection->getProperty('response');
        $response->setAccessible(true);
        $response->setValue($client, ['data' => $this->responseData]);
        return $client;
    }

    protected function listDocumentSummaries(string $startDate, string $endDate): array
    {
        if ($this->failSummaryReadAt === $this->summaryReadCount) {
            $this->summaryReadCount++;
            throw new RuntimeException('summary unavailable');
        }
        if ($this->snapshotFails && $this->summaryReadCount === 0) {
            $this->summaryReadCount++;
            throw new RuntimeException('snapshot unavailable');
        }
        if ($this->summaryReads === []) {
            $this->summaryReadCount++;
            return [];
        }
        $index = min($this->summaryReadCount, count($this->summaryReads) - 1);
        $this->summaryReadCount++;
        return $this->summaryReads[$index];
    }

    public function getDocument(string $uuid): array
    {
        $this->documentReadCount++;
        if (($this->detailSequences[$uuid] ?? []) !== []) {
            $outcome = array_shift($this->detailSequences[$uuid]);
            if ($outcome instanceof Throwable) throw $outcome;
            return $outcome;
        }
        if (isset($this->documentFailures[$uuid])) {
            throw new RuntimeException('structured detail unavailable');
        }
        return $this->details[$uuid] ?? [];
    }

    public function getHtml(string $uuid, bool $signed = true): mixed
    {
        $this->htmlCalls[] = ['uuid' => $uuid, 'signed' => $signed];
        $read = $this->htmlReadCount++;
        if ($this->failHtmlReadAt === $read) {
            throw new RuntimeException('temporary html failure');
        }
        if (!array_key_exists($uuid, $this->htmlByUuid)) {
            throw new RuntimeException('html unavailable');
        }
        return $this->htmlByUuid[$uuid];
    }

    public function inspectHtmlCorrelation(string $html, string $uuid, array $payload): string
    {
        return $this->invoiceHtmlCorrelationStatus($html, $uuid, $payload);
    }

    protected function waitForDraftVisibility(int $attempt): void {}
}

final class GibDraftCorrelationTest extends TestCase
{
    private const OLD_UUID = '11111111-1111-4111-8111-111111111111';
    private const WRONG_UUID = '22222222-2222-4222-8222-222222222222';
    private const CREATED_UUID = '33333333-3333-4333-8333-333333333333';
    private const SECOND_UUID = '44444444-4444-4444-8444-444444444444';

    /** @return array<string, mixed> */
    private function payload(): array
    {
        return [
            'faturaTarihi' => '13/07/2026',
            'vknTckn' => '11111111111',
            'odenecekTutar' => 120.00,
            'belgeNumarasi' => '',
        ];
    }

    /** @return array<string, mixed> */
    private function matchingDetail(string $vkn = '11111111111'): array
    {
        return [
            'faturaTarihi' => '13/07/2026',
            'vknTckn' => $vkn,
            'odenecekTutar' => '120,00',
        ];
    }

    private function matchingHtml(
        string $uuid = self::CREATED_UUID,
        string $recipient = '11111111111',
        string $total = '120.00',
        ?string $order = 'ORDER-123',
        bool $encodeJson = false,
        bool $closeBody = true
    ): string {
        $qr = json_encode([
            'vkntckn' => '9999999999',
            'avkntckn' => $recipient,
            'senaryo' => 'EARSIVFATURA',
            'tip' => 'SATIS',
            'tarih' => '2026-07-13',
            'ettn' => $uuid,
            'parabirimi' => 'TRY',
            'odenecek' => $total,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        self::assertIsString($qr);
        if ($encodeJson) {
            $qr = htmlspecialchars($qr, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        $orderRow = $order === null
            ? ''
            : '<tr><td>Sipari&#351; No:</td><td>'
                . htmlspecialchars($order, ENT_QUOTES | ENT_HTML5, 'UTF-8') . '</td></tr>';

        return '<!doctype html><html><body>'
            . '<div id="qrvalue">' . $qr . '</div>'
            . '<table id="despatchTable"><tbody>' . $orderRow . '</tbody></table>'
            . ($closeBody ? '</body>' : '') . '</html>';
    }

    public function testCreateDraftCorrelatesOnlyNewStronglyMatchingUuid(): void
    {
        $gib = new GibDraftCorrelationFake();
        $before = [['ettn' => self::OLD_UUID]];
        $after = [
            ['ettn' => self::OLD_UUID],
            ['ettn' => self::WRONG_UUID],
            ['ettn' => self::CREATED_UUID],
        ];
        $gib->summaryReads = [$before, $after, $after];
        $gib->details = [
            self::WRONG_UUID => $this->matchingDetail('99999999999'),
            self::CREATED_UUID => $this->matchingDetail(),
        ];

        $this->assertTrue($gib->createDraft($this->payload()));
        $this->assertSame(self::CREATED_UUID, $gib->lastId());
        $this->assertSame('', $gib->sentPayload['faturaUuid']);
        $this->assertArrayNotHasKey('ettn', $gib->sentPayload);
    }

    public function testCreateDraftRejectsTwoMatchingNewDocumentsAsAmbiguous(): void
    {
        $gib = new GibDraftCorrelationFake();
        $after = [
            ['ettn' => self::CREATED_UUID],
            ['ettn' => self::SECOND_UUID],
        ];
        $gib->summaryReads = [[], $after];
        $gib->details = [
            self::CREATED_UUID => $this->matchingDetail(),
            self::SECOND_UUID => $this->matchingDetail(),
        ];

        try {
            $gib->createDraft($this->payload());
            $this->fail('Ambiguous creation must not be reported as successful.');
        } catch (DraftCorrelationException) {
            $this->assertSame('', $gib->lastId());
        }
    }

    public function testModelUuidIsClearedWhenCorrelationFails(): void
    {
        $model = InvoiceModel::new([
            'vknTckn' => '11111111111',
            'tarih' => '13/07/2026',
            'malHizmetListe' => [[
                'malHizmet' => 'Test',
                'miktar' => 1,
                'birimFiyat' => 100,
                'kdvOrani' => 20,
            ]],
        ]);
        $this->assertNotSame('', $model->getUuid(), 'model starts with a local UUID');

        $gib = new GibDraftCorrelationFake();
        $gib->summaryReads = [[], [], [], [], [], [], []];

        $this->expectException(DraftCorrelationException::class);
        try {
            $gib->createDraft($model);
        } finally {
            $this->assertSame('', $model->getUuid());
            $this->assertSame('', $gib->lastId());
        }
    }

    public function testModelUuidIsClearedWhenPreRequestSnapshotFails(): void
    {
        $model = InvoiceModel::new(['vknTckn' => '11111111111']);
        $gib = new GibDraftCorrelationFake();
        $gib->snapshotFails = true;

        $this->expectException(DraftPreflightException::class);
        try {
            $gib->createDraft($model);
        } finally {
            $this->assertSame('', $model->getUuid());
            $this->assertSame([], $gib->sentPayload, 'mutating request was never sent');
        }
    }

    public function testExplicitUuidInArrayResponseSkipsAfterCreateGuessing(): void
    {
        $gib = new GibDraftCorrelationFake();
        $after = [['ettn' => self::CREATED_UUID, 'onayDurumu' => 'Onaylanmadi']];
        $gib->summaryReads = [[], $after, $after];
        $gib->responseData = [
            'message' => 'ok',
            'result' => ['faturaUuid' => self::CREATED_UUID],
        ];
        $gib->details[self::CREATED_UUID] = $this->matchingDetail();

        $this->assertTrue($gib->createDraft($this->payload()));
        $this->assertSame(self::CREATED_UUID, $gib->lastId());
        $this->assertSame(3, $gib->summaryReadCount, 'response UUID must be stable in two list reads');
    }

    public function testExplicitUuidInJsonStringResponseIsSupported(): void
    {
        $gib = new GibDraftCorrelationFake();
        $after = [['ettn' => self::CREATED_UUID, 'onayDurumu' => 'Onaylanmadi']];
        $gib->summaryReads = [[], $after, $after];
        $gib->responseData = json_encode([
            'message' => 'Fatura başarıyla oluşturuldu.',
            'ettn' => self::CREATED_UUID,
        ], JSON_UNESCAPED_UNICODE);
        $gib->details[self::CREATED_UUID] = $this->matchingDetail();

        $this->assertTrue($gib->createDraft($this->payload()));
        $this->assertSame(self::CREATED_UUID, $gib->lastId());
    }

    public function testExplicitUuidAsScalarResponseIsSupported(): void
    {
        $gib = new GibDraftCorrelationFake();
        $after = [['ettn' => self::CREATED_UUID, 'onayDurumu' => 'Onaylanmadi']];
        $gib->summaryReads = [[], $after, $after];
        $gib->responseData = self::CREATED_UUID;
        $gib->details[self::CREATED_UUID] = $this->matchingDetail();

        $this->assertTrue($gib->createDraft($this->payload()));
        $this->assertSame(self::CREATED_UUID, $gib->lastId());
        $this->assertSame(3, $gib->summaryReadCount);
    }

    public function testExplicitResponseUuidUsesStableListWhenDetailEndpointsAreUnavailable(): void
    {
        $gib = new GibDraftCorrelationFake();
        $after = [['ettn' => self::CREATED_UUID]];
        $gib->summaryReads = [[], $after, $after];
        $gib->responseData = self::CREATED_UUID;
        $gib->documentFailures[self::CREATED_UUID] = true;

        $this->assertTrue($gib->createDraft($this->payload()));
        $this->assertSame(self::CREATED_UUID, $gib->lastId());
        $this->assertSame(0, $gib->documentReadCount);
        $this->assertSame([], $gib->htmlCalls, 'response UUID path must not depend on detail APIs');
    }

    public function testExplicitResponseUuidMustNotExistInPreCreateSnapshot(): void
    {
        $gib = new GibDraftCorrelationFake();
        $gib->summaryReads = [[['ettn' => self::CREATED_UUID]]];
        $gib->responseData = self::CREATED_UUID;

        $this->expectException(DraftCorrelationException::class);
        $this->expectExceptionMessage('yeni bir taslaga ait degil');
        $gib->createDraft($this->payload());
    }

    public function testExplicitResponseUuidMustBeVisibleOnConsecutiveListReads(): void
    {
        $gib = new GibDraftCorrelationFake();
        $after = [['ettn' => self::CREATED_UUID]];
        $gib->summaryReads = [[], $after, [], $after, [], []];
        $gib->responseData = self::CREATED_UUID;

        $this->expectException(DraftCorrelationException::class);
        $this->expectExceptionMessage('iki ardisik');
        $gib->createDraft($this->payload());
    }

    public function testExplicitResponseUuidMustBeUniqueInEachListRead(): void
    {
        $gib = new GibDraftCorrelationFake();
        $duplicate = [
            ['ettn' => self::CREATED_UUID],
            ['ettn' => self::CREATED_UUID],
        ];
        $gib->summaryReads = [[], $duplicate, $duplicate];
        $gib->responseData = self::CREATED_UUID;

        $this->expectException(DraftCorrelationException::class);
        $this->expectExceptionMessage('tekil degildi');
        $gib->createDraft($this->payload());
    }

    public function testExplicitResponseUuidRetriesTransientListFailure(): void
    {
        $gib = new GibDraftCorrelationFake();
        $after = [['ettn' => self::CREATED_UUID]];
        $gib->summaryReads = [[], $after, $after, $after];
        $gib->failSummaryReadAt = 1;
        $gib->responseData = self::CREATED_UUID;
        $gib->details[self::CREATED_UUID] = $this->matchingDetail();

        $this->assertTrue($gib->createDraft($this->payload()));
        $this->assertSame(self::CREATED_UUID, $gib->lastId());
        $this->assertSame(4, $gib->summaryReadCount);
    }

    public function testLaggingStructuredDetailCannotVetoStableExplicitResponseUuid(): void
    {
        $gib = new GibDraftCorrelationFake();
        $after = [['ettn' => self::CREATED_UUID, 'onayDurumu' => 'Onaylanmadi']];
        $gib->summaryReads = [[], $after, $after];
        $gib->responseData = self::CREATED_UUID;
        $gib->details[self::CREATED_UUID] = $this->matchingDetail('99999999999');
        $gib->htmlByUuid[self::CREATED_UUID] = $this->matchingHtml();

        $this->assertTrue($gib->createDraft($this->payload()));
        $this->assertSame(self::CREATED_UUID, $gib->lastId());
        $this->assertSame(0, $gib->documentReadCount);
        $this->assertSame([], $gib->htmlCalls);
    }

    public function testDecodedCreateRejectionHasDedicatedExceptionType(): void
    {
        $gib = new GibDraftCorrelationFake();
        $gib->summaryReads = [[]];
        $gib->responseData = 'Fatura olusturulamadi.';

        $this->expectException(DraftRejectedException::class);
        $gib->createDraft($this->payload());
    }

    public function testPostSuccessSummaryFailureIsRetriedAndStillReportedAsCorrelationUnknown(): void
    {
        $gib = new GibDraftCorrelationFake();
        $gib->summaryReads = [[]];
        $gib->failSummaryReadAt = 1;

        $this->expectException(DraftCorrelationException::class);
        $this->expectExceptionMessage('kararli bicimde okunamadi');
        $gib->createDraft($this->payload());
    }

    public function testUnknownDecodedCreateResponseRemainsUncertain(): void
    {
        $gib = new GibDraftCorrelationFake();
        $gib->summaryReads = [[]];
        $gib->responseData = ['message' => 'ok'];

        $this->expectException(DraftCorrelationException::class);
        $gib->createDraft($this->payload());
    }

    public function testRejectedResponseWithNestedMetadataUuidIsConflictingNotSuccessful(): void
    {
        $gib = new GibDraftCorrelationFake();
        $gib->summaryReads = [[]];
        $gib->responseData = [
            'success' => false,
            'meta' => ['uuid' => self::CREATED_UUID],
        ];

        $this->expectException(DraftCorrelationException::class);
        $gib->createDraft($this->payload());
    }

    public function testTopLevelSuccessIsNotOverriddenBySecondaryWarningText(): void
    {
        $gib = new GibDraftCorrelationFake();
        $after = [['ettn' => self::CREATED_UUID]];
        $gib->summaryReads = [[], $after, $after];
        $gib->details[self::CREATED_UUID] = $this->matchingDetail();
        $gib->responseData = [
            'success' => true,
            'warning' => 'E-posta kaydedilemedi',
        ];

        $this->assertTrue($gib->createDraft($this->payload()));
        $this->assertSame(self::CREATED_UUID, $gib->lastId());
    }

    public function testCorrelationCandidateMustRemainVisibleOnConsecutiveReads(): void
    {
        $gib = new GibDraftCorrelationFake();
        $gib->summaryReads = [
            [],
            [['ettn' => self::CREATED_UUID]],
            [],
            [['ettn' => self::CREATED_UUID]],
            [],
            [],
            [],
        ];
        $gib->details[self::CREATED_UUID] = $this->matchingDetail();

        $this->expectException(DraftCorrelationException::class);
        $gib->createDraft($this->payload());
    }

    public function testPositiveCorrelationIsIndependentlyRereadBeforeAcceptance(): void
    {
        $gib = new GibDraftCorrelationFake();
        $after = [['ettn' => self::CREATED_UUID]];
        $gib->summaryReads = [[], $after, $after];
        $gib->detailSequences[self::CREATED_UUID] = [
            $this->matchingDetail(),
            $this->matchingDetail('99999999999'),
        ];
        $gib->details[self::CREATED_UUID] = $this->matchingDetail('99999999999');

        try {
            $gib->createDraft($this->payload());
            self::fail('One stale positive detail read must not bind the UUID.');
        } catch (DraftCorrelationException) {
            $this->assertGreaterThanOrEqual(2, $gib->documentReadCount);
            $this->assertSame('', $gib->lastId());
        }
    }

    public function testCorrelationWaitsForDelayedPortalVisibility(): void
    {
        $gib = new GibDraftCorrelationFake();
        $after = [['ettn' => self::CREATED_UUID]];
        $gib->summaryReads = [
            [], // pre-create snapshot
            [], [], [], [], [], [], // the former six-attempt window
            $after,
            $after,
        ];
        $gib->details[self::CREATED_UUID] = $this->matchingDetail();

        $this->assertTrue($gib->createDraft($this->payload()));
        $this->assertSame(self::CREATED_UUID, $gib->lastId());
    }

    public function testSnapshotWithInvalidSummaryFailsBeforeMutation(): void
    {
        $gib = new GibDraftCorrelationFake();
        $gib->summaryReads = [[['message' => 'malformed summary']]];

        $this->expectException(DraftPreflightException::class);
        try {
            $gib->createDraft($this->payload());
        } finally {
            $this->assertSame([], $gib->sentPayload);
        }
    }

    public function testSoleNewCoreMatchCorrelatesWhenPortalOmitsOrderNumber(): void
    {
        $gib = new GibDraftCorrelationFake();
        $after = [['ettn' => self::CREATED_UUID]];
        $gib->summaryReads = [[], $after, $after];
        $gib->details[self::CREATED_UUID] = $this->matchingDetail();
        $payload = $this->payload();
        $payload['siparisNumarasi'] = 'ORDER-123';

        $this->assertTrue($gib->createDraft($payload));
        $this->assertSame(self::CREATED_UUID, $gib->lastId());
    }

    public function testDifferentOrderNumberNeverUsesMissingOrderFallback(): void
    {
        $gib = new GibDraftCorrelationFake();
        $after = [['ettn' => self::CREATED_UUID]];
        $gib->summaryReads = [[], $after];
        $gib->details[self::CREATED_UUID] = array_merge($this->matchingDetail(), [
            'siparisNumarasi' => 'ORDER-999',
        ]);
        $payload = $this->payload();
        $payload['siparisNumarasi'] = 'ORDER-123';

        $this->expectException(DraftCorrelationException::class);
        $gib->createDraft($payload);
    }

    public function testMissingOrderFallbackIsBlockedByAnySecondNewUuid(): void
    {
        $gib = new GibDraftCorrelationFake();
        $after = [
            ['ettn' => self::CREATED_UUID],
            ['ettn' => self::SECOND_UUID],
        ];
        $gib->summaryReads = [[], $after];
        $gib->details[self::CREATED_UUID] = $this->matchingDetail();
        $gib->details[self::SECOND_UUID] = $this->matchingDetail('99999999999');
        $payload = $this->payload();
        $payload['siparisNumarasi'] = 'ORDER-123';

        $this->expectException(DraftCorrelationException::class);
        $gib->createDraft($payload);
    }

    public function testAllowedWrapperAndEmptyPrimaryAliasesAreCanonicalized(): void
    {
        $gib = new GibDraftCorrelationFake();
        $after = [['ettn' => self::CREATED_UUID]];
        $gib->summaryReads = [[], $after, $after];
        $gib->details[self::CREATED_UUID] = [
            'data' => [
                'faturaTarihi' => '',
                'belgeTarihi' => '13/07/2026',
                'vknTckn' => '',
                'aliciVknTckn' => '11111111111',
                'odenecekTutar' => '',
                'vergilerDahilToplamTutar' => '120,00',
            ],
        ];

        $this->assertTrue($gib->createDraft($this->payload()));
        $this->assertSame(self::CREATED_UUID, $gib->lastId());
    }

    public function testConflictingRecipientAliasesRemainUncertain(): void
    {
        $gib = new GibDraftCorrelationFake();
        $after = [['ettn' => self::CREATED_UUID]];
        $gib->summaryReads = [[], $after];
        $gib->details[self::CREATED_UUID] = array_merge($this->matchingDetail(), [
            'aliciVknTckn' => '99999999999',
        ]);
        $gib->htmlByUuid[self::CREATED_UUID] = $this->matchingHtml();

        try {
            $gib->createDraft($this->payload());
            self::fail('Conflicting structured aliases must not be overridden by HTML.');
        } catch (DraftCorrelationException) {
            $this->assertSame([], $gib->htmlCalls);
        }
    }

    public function testIncompleteStructuredDetailFallsBackToHtml(): void
    {
        $gib = new GibDraftCorrelationFake();
        $after = [[
            'ettn' => self::CREATED_UUID,
            'onayDurumu' => 'Onaylanmadi',
        ]];
        $gib->summaryReads = [[], $after, $after];
        $gib->details[self::CREATED_UUID] = ['ettn' => self::CREATED_UUID];
        $gib->htmlByUuid[self::CREATED_UUID] = $this->matchingHtml();
        $payload = $this->payload();
        $payload['siparisNumarasi'] = 'ORDER-123';

        $this->assertTrue($gib->createDraft($payload));
        $this->assertSame(self::CREATED_UUID, $gib->lastId());
        $this->assertCount(2, $gib->htmlCalls);
    }

    public function testHtmlViewCorrelatesNewUuidWhenStructuredDetailThrows(): void
    {
        $gib = new GibDraftCorrelationFake();
        $after = [[
            'ettn' => self::CREATED_UUID,
            'onayDurumu' => 'Onaylanmadi',
        ]];
        $gib->summaryReads = [[], $after, $after];
        $gib->documentFailures[self::CREATED_UUID] = true;
        $gib->htmlByUuid[self::CREATED_UUID] = $this->matchingHtml();
        $payload = $this->payload();
        $payload['siparisNumarasi'] = 'ORDER-123';

        $this->assertTrue($gib->createDraft($payload));
        $this->assertSame(self::CREATED_UUID, $gib->lastId());
        $this->assertSame([
            ['uuid' => self::CREATED_UUID, 'signed' => false],
            ['uuid' => self::CREATED_UUID, 'signed' => false],
        ], $gib->htmlCalls);
    }

    public function testHtmlRecipientMismatchCannotCorrelateNewUuid(): void
    {
        $gib = new GibDraftCorrelationFake();
        $after = [[
            'ettn' => self::CREATED_UUID,
            'onayDurumu' => 'Onaylanmadi',
        ]];
        $gib->summaryReads = [[], $after, $after];
        $gib->documentFailures[self::CREATED_UUID] = true;
        $gib->htmlByUuid[self::CREATED_UUID] = $this->matchingHtml(
            recipient: '99999999999'
        );

        try {
            $gib->createDraft($this->payload());
            self::fail('HTML recipient mismatch must remain fail-closed.');
        } catch (DraftCorrelationException) {
            $this->assertSame('', $gib->lastId());
            $this->assertGreaterThanOrEqual(1, count($gib->htmlCalls));
            $this->assertLessThanOrEqual(6, count($gib->htmlCalls));
        }
    }

    public function testHtmlQrUuidMustMatchRequestedCandidate(): void
    {
        $gib = new GibDraftCorrelationFake();
        $payload = $this->payload();
        $payload['siparisNumarasi'] = 'ORDER-123';

        $status = $gib->inspectHtmlCorrelation(
            $this->matchingHtml(uuid: self::SECOND_UUID),
            self::CREATED_UUID,
            $payload
        );

        $this->assertSame('mismatch', $status);
    }

    public function testHtmlParserAcceptsEntityJsonAndIncompleteBody(): void
    {
        $gib = new GibDraftCorrelationFake();
        $payload = $this->payload();
        $payload['siparisNumarasi'] = 'ORDER-123';

        $status = $gib->inspectHtmlCorrelation(
            $this->matchingHtml(
                recipient: "11111111111\u{00A0}",
                encodeJson: true,
                closeBody: false
            ),
            self::CREATED_UUID,
            $payload
        );

        $this->assertSame('strong', $status);
    }

    public function testHtmlParserRecognizesUppercaseTurkishOrderLabel(): void
    {
        $gib = new GibDraftCorrelationFake();
        $payload = $this->payload();
        $payload['siparisNumarasi'] = 'ORDER-123';
        $html = str_replace(
            'Sipari&#351; No:',
            'S&#304;PAR&#304;&#350; NO:',
            $this->matchingHtml(order: 'ORDER-999')
        );

        $this->assertSame(
            'mismatch',
            $gib->inspectHtmlCorrelation($html, self::CREATED_UUID, $payload)
        );
    }

    public function testHtmlWithoutOrderRowRemainsWeakMissingOrder(): void
    {
        $gib = new GibDraftCorrelationFake();
        $payload = $this->payload();
        $payload['siparisNumarasi'] = 'ORDER-123';

        $this->assertSame(
            'weak_missing_order',
            $gib->inspectHtmlCorrelation(
                $this->matchingHtml(order: null),
                self::CREATED_UUID,
                $payload
            )
        );
    }

    public function testHtmlParserIgnoresScriptAndFreeFormOrderText(): void
    {
        $gib = new GibDraftCorrelationFake();
        $html = '<html><body><script id="qrvalue">'
            . '{"ettn":"' . self::CREATED_UUID . '","avkntckn":"11111111111",'
            . '"tarih":"2026-07-13","odenecek":"120.00"}'
            . '</script><p>Siparis No: ORDER-123</p></body></html>';

        $this->assertSame(
            'unresolved',
            $gib->inspectHtmlCorrelation($html, self::CREATED_UUID, $this->payload())
        );
    }

    public function testHtmlParserRejectsScriptNestedInsideQrContainer(): void
    {
        $gib = new GibDraftCorrelationFake();
        $qr = '{"ettn":"' . self::CREATED_UUID . '","avkntckn":"11111111111",'
            . '"tarih":"2026-07-13","odenecek":"120.00"}';
        $html = '<html><body><div id="qrvalue"><script>' . $qr
            . '</script></div></body></html>';

        $this->assertSame(
            'unresolved',
            $gib->inspectHtmlCorrelation($html, self::CREATED_UUID, $this->payload())
        );
    }

    public function testHtmlParserRejectsUnicodeEscapedDuplicateRequiredKey(): void
    {
        $gib = new GibDraftCorrelationFake();
        $qr = '{"ettn":"' . self::CREATED_UUID . '",'
            . '"\\u0065ttn":"' . self::SECOND_UUID . '",'
            . '"avkntckn":"11111111111","tarih":"2026-07-13","odenecek":"120.00"}';
        $html = '<html><body><div id="qrvalue">' . $qr . '</div></body></html>';

        $this->assertSame(
            'unresolved',
            $gib->inspectHtmlCorrelation($html, self::CREATED_UUID, $this->payload())
        );
    }

    public function testHtmlParserRejectsNonNumericQrAmount(): void
    {
        $gib = new GibDraftCorrelationFake();

        $this->assertSame(
            'unresolved',
            $gib->inspectHtmlCorrelation(
                $this->matchingHtml(total: '120.00 TRY'),
                self::CREATED_UUID,
                $this->payload()
            )
        );
    }

    public function testInvalidRecipientFailsBeforeSnapshotOrMutation(): void
    {
        $gib = new GibDraftCorrelationFake();
        $payload = $this->payload();
        $payload['vknTckn'] = '***';

        $this->expectException(DraftPreflightException::class);
        try {
            $gib->createDraft($payload);
        } finally {
            $this->assertSame(0, $gib->summaryReadCount);
            $this->assertSame([], $gib->sentPayload);
        }
    }

    public function testExistingDraftInspectionIsReadOnlyAndStable(): void
    {
        $gib = new GibDraftCorrelationFake();
        $summary = [[
            'ettn' => self::CREATED_UUID,
            'onayDurumu' => 'Onaylanmadı',
        ]];
        $gib->summaryReads = [$summary, $summary];
        $gib->details[self::CREATED_UUID] = array_merge($this->matchingDetail(), [
            'siparisNumarasi' => 'ORDER-123',
        ]);
        $payload = $this->payload();
        $payload['siparisNumarasi'] = 'ORDER-123';

        $result = $gib->inspectInvoiceDraftForPayload(self::CREATED_UUID, $payload);

        $this->assertSame(self::CREATED_UUID, $result['uuid']);
        $this->assertFalse($result['signed']);
        $this->assertSame([], $gib->sentPayload, 'inspection must not call createDraft');
    }

    public function testExistingSignedDraftInspectionFallsBackToReadOnlyHtml(): void
    {
        $gib = new GibDraftCorrelationFake();
        $summary = [[
            'ettn' => self::CREATED_UUID,
            'onayDurumu' => 'Onaylandi',
        ]];
        $gib->summaryReads = [$summary, $summary];
        $gib->documentFailures[self::CREATED_UUID] = true;
        $gib->htmlByUuid[self::CREATED_UUID] = $this->matchingHtml();
        $payload = $this->payload();
        $payload['siparisNumarasi'] = 'ORDER-123';

        $result = $gib->inspectInvoiceDraftForPayload(self::CREATED_UUID, $payload);

        $this->assertTrue($result['signed']);
        $this->assertSame('strong', $result['matchStrength']);
        $this->assertSame([
            ['uuid' => self::CREATED_UUID, 'signed' => true],
            ['uuid' => self::CREATED_UUID, 'signed' => true],
        ], $gib->htmlCalls);
        $this->assertSame([], $gib->sentPayload, 'HTML inspection must remain read-only');
    }

    public function testExistingDraftInspectionRetriesTransientListFailure(): void
    {
        $gib = new GibDraftCorrelationFake();
        $summary = [[
            'ettn' => self::CREATED_UUID,
            'onayDurumu' => 'Onaylanmadi',
        ]];
        $gib->summaryReads = [$summary, $summary, $summary];
        $gib->failSummaryReadAt = 0;
        $gib->details[self::CREATED_UUID] = array_merge($this->matchingDetail(), [
            'siparisNumarasi' => 'ORDER-123',
        ]);
        $payload = $this->payload();
        $payload['siparisNumarasi'] = 'ORDER-123';

        $result = $gib->inspectInvoiceDraftForPayload(self::CREATED_UUID, $payload);

        $this->assertSame(self::CREATED_UUID, $result['uuid']);
        $this->assertSame(3, $gib->summaryReadCount);
    }

    public function testExistingDraftInspectionRetriesTransientHtmlFailure(): void
    {
        $gib = new GibDraftCorrelationFake();
        $summary = [[
            'ettn' => self::CREATED_UUID,
            'onayDurumu' => 'Onaylandi',
        ]];
        $gib->summaryReads = [$summary, $summary, $summary];
        $gib->documentFailures[self::CREATED_UUID] = true;
        $gib->htmlByUuid[self::CREATED_UUID] = $this->matchingHtml();
        $gib->failHtmlReadAt = 0;
        $payload = $this->payload();
        $payload['siparisNumarasi'] = 'ORDER-123';

        $result = $gib->inspectInvoiceDraftForPayload(self::CREATED_UUID, $payload);

        $this->assertTrue($result['signed']);
        $this->assertSame(3, $gib->htmlReadCount);
        $this->assertSame([], $gib->sentPayload);
    }

    public function testExistingDraftInspectionRequiresExactOrderNumber(): void
    {
        $gib = new GibDraftCorrelationFake();
        $summary = [[
            'ettn' => self::CREATED_UUID,
            'onayDurumu' => 'Onaylanmadı',
        ]];
        $gib->summaryReads = [$summary];
        $gib->details[self::CREATED_UUID] = $this->matchingDetail();
        $payload = $this->payload();
        $payload['siparisNumarasi'] = 'ORDER-123';

        $this->expectException(DraftCorrelationException::class);
        $this->expectExceptionMessage('siparis numarasi');
        $gib->inspectInvoiceDraftForPayload(self::CREATED_UUID, $payload);
    }

    public function testExistingDraftInspectionCanExplicitlyAcceptMissingOrder(): void
    {
        $gib = new GibDraftCorrelationFake();
        $summary = [[
            'ettn' => self::CREATED_UUID,
            'onayDurumu' => 'Onaylanmadı',
        ]];
        $gib->summaryReads = [$summary, $summary];
        $gib->details[self::CREATED_UUID] = $this->matchingDetail();
        $payload = $this->payload();
        $payload['siparisNumarasi'] = 'ORDER-123';

        $result = $gib->inspectInvoiceDraftForPayload(self::CREATED_UUID, $payload, true);

        $this->assertSame('weak_missing_order', $result['matchStrength']);
        $this->assertSame(self::CREATED_UUID, $result['uuid']);
        $this->assertSame([], $gib->sentPayload);
    }

    public function testDelayedReconciliationFindsOnlyStableStrongMatch(): void
    {
        $gib = new GibDraftCorrelationFake();
        $summaries = [
            [
                'ettn' => self::WRONG_UUID,
                'onayDurumu' => 'Onaylanmadi',
                'belgeTarihi' => '13/07/2026',
                'aliciVknTckn' => '99999999999',
            ],
            [
                'ettn' => self::CREATED_UUID,
                'onayDurumu' => 'Onaylandi',
                'belgeTarihi' => '13/07/2026',
                'aliciVknTckn' => '11111111111',
            ],
        ];
        $gib->summaryReads = [$summaries, $summaries];
        $gib->details[self::CREATED_UUID] = array_merge($this->matchingDetail(), [
            'siparisNumarasi' => 'ORDER-123',
        ]);
        $payload = $this->payload();
        $payload['siparisNumarasi'] = 'ORDER-123';

        $result = $gib->findInvoiceDraftForPayload($payload);

        $this->assertSame(self::CREATED_UUID, $result['uuid']);
        $this->assertTrue($result['signed']);
        $this->assertSame('strong', $result['matchStrength']);
        $this->assertSame(2, $gib->summaryReadCount);
        $this->assertSame(2, $gib->documentReadCount);
        $this->assertSame([], $gib->sentPayload);
    }

    public function testDelayedReconciliationRejectsMultipleMatchingDrafts(): void
    {
        $gib = new GibDraftCorrelationFake();
        $summaries = [
            ['ettn' => self::CREATED_UUID, 'onayDurumu' => 'Onaylanmadi'],
            ['ettn' => self::SECOND_UUID, 'onayDurumu' => 'Onaylanmadi'],
        ];
        $gib->summaryReads = [$summaries];
        $matching = array_merge($this->matchingDetail(), ['siparisNumarasi' => 'ORDER-123']);
        $gib->details[self::CREATED_UUID] = $matching;
        $gib->details[self::SECOND_UUID] = $matching;
        $payload = $this->payload();
        $payload['siparisNumarasi'] = 'ORDER-123';

        $this->expectException(DraftCorrelationException::class);
        $this->expectExceptionMessage('birden fazla taslak');
        $gib->findInvoiceDraftForPayload($payload);
    }

    public function testDelayedReconciliationFailsClosedForUnreadablePossibleCandidate(): void
    {
        $gib = new GibDraftCorrelationFake();
        $summaries = [
            ['ettn' => self::CREATED_UUID, 'onayDurumu' => 'Onaylanmadi'],
            ['ettn' => self::SECOND_UUID, 'onayDurumu' => 'Onaylanmadi'],
        ];
        $gib->summaryReads = [$summaries];
        $gib->details[self::CREATED_UUID] = array_merge($this->matchingDetail(), [
            'siparisNumarasi' => 'ORDER-123',
        ]);
        $gib->documentFailures[self::SECOND_UUID] = true;
        $payload = $this->payload();
        $payload['siparisNumarasi'] = 'ORDER-123';

        $this->expectException(DraftCorrelationException::class);
        $this->expectExceptionMessage('olasi bir taslak');
        $gib->findInvoiceDraftForPayload($payload);
    }

    public function testUnreadableSecondNewCandidatePreventsFalseSingletonCorrelation(): void
    {
        $gib = new GibDraftCorrelationFake();
        $after = [
            ['ettn' => self::CREATED_UUID],
            ['ettn' => self::SECOND_UUID],
        ];
        $gib->summaryReads = [[], $after, $after, $after, $after, $after, $after];
        $gib->details[self::CREATED_UUID] = $this->matchingDetail();
        $gib->details[self::SECOND_UUID] = [];

        $this->expectException(DraftCorrelationException::class);
        $gib->createDraft($this->payload());
    }

    public function testExplicitRejectedStatusCannotBeOverriddenBySuccessMessage(): void
    {
        $gib = new GibDraftCorrelationFake(DocumentType::ProducerReceipt);
        $gib->responseData = [
            'success' => false,
            'message' => 'Islem basariyla tamamlandi',
        ];

        $this->expectException(DraftCorrelationException::class);
        $gib->createDraft(['belgeNumarasi' => '']);
    }
}
