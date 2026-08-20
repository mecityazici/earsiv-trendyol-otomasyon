<?php

declare(strict_types=1);

namespace Mlevent\Fatura;

use Mlevent\Fatura\Enums\DocumentType;
use Mlevent\Fatura\Enums\ObjectionMethod;
use Mlevent\Fatura\Enums\Type;
use Mlevent\Fatura\Exceptions\ApiException;
use Mlevent\Fatura\Exceptions\DraftCorrelationException;
use Mlevent\Fatura\Exceptions\DraftPreflightException;
use Mlevent\Fatura\Exceptions\DraftRejectedException;
use Mlevent\Fatura\Exceptions\InvalidArgumentException;
use Mlevent\Fatura\Exceptions\InvalidFormatException;
use Mlevent\Fatura\Interfaces\ModelInterface;
use Mlevent\Fatura\Models\UserDataModel;
use Mlevent\Fatura\Utils\FormatValidator;
use Ramsey\Uuid\Uuid;

class Gib
{    
    /**
     * Api
     */
    protected const API = [
        'gateways' => [
            'prod' => 'https://earsivportal.efatura.gov.tr',
            'test' => 'https://earsivportaltest.efatura.gov.tr',
        ],
        'paths' => [
            'esign'    => '/earsiv-services/esign',
            'login'    => '/earsiv-services/assos-login',
            'dispatch' => '/earsiv-services/dispatch',
            'download' => '/earsiv-services/download',
        ]
    ];

    /**
     * @var array
     */
    protected array $column  = [];
    protected array $filters = [];
    protected array $limit   = [];

    /**
     * @var string
     */
    protected string $lastId = '';
    
    /**
     * @var integer
     */
    protected int $rowCount = 0;

    /**
     * Safe, non-sensitive explanation of the last UUID correlation failure.
     * It deliberately contains no invoice values or recipient information.
     */
    protected string $draftCorrelationDiagnostic = '';

    /**
     * @var boolean
     */
    protected bool $sortByDesc = false;

    /**
     * @var string|array
     */
    protected string|array $uuid;

    /**
     * __construct
     *
     * @param DocumentType $documentType
     * @param boolean      $testMode
     * @param string|null  $username
     * @param string|null  $password
     * @param string|null  $token
     */
    public function __construct(
        protected DocumentType $documentType = DocumentType::Invoice,
        protected bool         $testMode     = false,
        protected ?string      $username     = null,
        protected ?string      $password     = null,
        protected ?string      $token        = null,
    ) {}

    /**
     * testMode
     */
    public function testMode(): self
    {
        $this->testMode = true;
        return $this;
    }
    
    /**
     * setCredentials
     */
    public function setCredentials(string $username = null, string $password = null): self
    {
        $this->username = $username;
        $this->password = $password;
        return $this;
    }
    
    /**
     * getCredentials
     */
    public function getCredentials(): array
    {
        return [
            'username' => $this->username, 
            'password' => $this->password
        ];
    }
    
    /**
     * setTestCredentials
     */
    public function setTestCredentials(string $username = null, string $password = null): self
    {   
        if ($username && $password) {
            return $this->testMode()->setCredentials($username, $password);
        }
        return $this->testMode()->setCredentials(...$this->getTestCredentials());
    }

    /**
     * getTestCredentials
     */
    public function getTestCredentials(): array
    {
        $response = new Client($this->getGateway('esign'), [
            'assoscmd' => 'kullaniciOner',
            'rtype'    => 'json',
        ]);
        if (!$response->get('userid')) {
            throw new ApiException('Şu anda sistemdeki tüm test hesapları kullanılıyor.');
        }
        return ['username' => $response->get('userid'), 'password' => '1'];
    }
    
    /**
     * setToken
     */
    public function setToken(string $token = null): self
    {
        $this->token = $token;
        return $this;
    }

    /**
     * getToken
     */
    public function getToken(): string
    {
        // token constructor'da null olabilir (login öncesi). ': string' dönüş tipi
        // null'da TypeError fırlatırdı; login'siz getToken() çağrıları için '' dön.
        return $this->token ?? '';
    }

    /**
     * setUuid
     */
    protected function setUuid(string|array $uuid): string|array
    {
        array_map(function ($id) {
            if (!Uuid::isValid($id)) {
                throw new InvalidArgumentException('Uuid doğrulanamadı.', $id);
            }
        }, (array) $uuid);

        return $this->uuid = $uuid;
    }

    /**
     * getUuid
     */
    protected function getUuid(): string|array
    {
        return $this->uuid;
    }
        
    /**
     * login
     */
    public function login(string $username = null, string $password = null): self
    {
        if ($username && $password) {
            $this->setCredentials($username, $password);
        }

        Client::resetSession();
        Client::setOrigin($this->getPortalBaseUrl());

        $response = new Client($this->getGateway('login'), [
            'assoscmd' => $this->testMode ? 'login' : 'anologin',
            'userid'   => $this->username,
            'sifre'    => $this->password,
            'sifre2'   => $this->password,
            'parola'   => $this->password,
        ]);

        $this->setToken($response->get('token'));
        $this->bootPortalSession();
        return $this;
    }

    /**
     * logout
     */
    public function logout(): bool
    {
        new Client($this->getGateway('login'), [
            'assoscmd' => 'logout',
            'token'    => $this->token,
        ]);

        $this->setCredentials();
        $this->setToken();
        Client::resetSession();
        return true;
    }
        
    /**
     * getRecipientData
     */
    public function getRecipientData(string $taxOrTrId): array
    {
        $response = new Client($this->getGateway('dispatch'), 
            $this->setParams(['SICIL_VEYA_MERNISTEN_BILGILERI_GETIR', 'RG_BASITFATURA'], [
                'vknTcknn' => $taxOrTrId
            ])
        );
        return $response->get('data');
    }
        
    /**
     * getUserData
     */
    public function getUserData(): array
    {
        $response = new Client($this->getGateway('dispatch'), 
            $this->setParams(['EARSIV_PORTAL_KULLANICI_BILGILERI_GETIR', 'RG_KULLANICI'])
        );
        return $response->get('data');
    }
    
    /**
     * updateUserData
     */
    public function updateUserData(UserDataModel|array $userData): bool
    {
        $userData = $userData instanceof UserDataModel 
            ? $userData->export() 
            : $userData;

        $response = new Client($this->getGateway('dispatch'), 
            $this->setParams(['EARSIV_PORTAL_KULLANICI_BILGILERI_KAYDET', 'RG_KULLANICI'], $userData)
        );
        return $response->get('data') ? true : false;
    }

    /**
     * Portalda kayıtlı GSM numarası
     */
    public function getPhoneNumber(): ?string
    {
        $response = new Client($this->getGateway('dispatch'), 
            $this->setParams(['EARSIV_PORTAL_TELEFONNO_SORGULA', 'RG_BASITTASLAKLAR'])
        );
        return $response->object('data')->telefon ?? null;
    }

    /**
     * Belge imzalamak için gerekli Operasyon ID bilgisi
     */
    public function startSmsVerification(): ?string
    {
        if (!$phoneNumber = $this->getPhoneNumber()) {
            return null;
        }
        $response = new Client($this->getGateway('dispatch'), 
            $this->setParams(['EARSIV_PORTAL_SMSSIFRE_GONDER', 'RG_SMSONAY'], [
                'CEPTEL'  => $phoneNumber, 
                'KCEPTEL' => false, 
                'TIP'     => ''
            ])
        );
        return $response->object('data')->oid ?? null;
    }

    /**
     * completeSmsVerification
     */
    public function completeSmsVerification(string $code, string $oid, array $documents): bool
    {
        $setToSign = array_map(function ($uuid) {
            return [
                'belgeTuru' => $this->documentType->value,
                'ettn'      => $uuid,
            ];
        }, $this->setUuid($documents));

        $requestPayload = [
            'DATA'  => $setToSign,
            'SIFRE' => $code,
            'OID'   => $oid,
            'OPR'   => 1,
        ];

        // Toplu imzada GİB tüm belgeleri tek çağrıda işler; büyük batch'lerde
        // varsayılan 60 sn timeout yetmeyebilir. İstemci tarafında kesilen çağrı
        // "yanlış kod" gibi görünüp akışı boşuna düşürür — bu çağrıya geniş süre tanı.
        $response = new Client($this->getGateway('dispatch'),
            $this->setParams(['0lhozfib5410mp', 'RG_SMSONAY'], $requestPayload),
            true,
            ['timeout' => 300]
        );

        $data = $response->get('data');
        if (is_array($data) && (string) ($data['sonuc'] ?? '') === '1') {
            $this->setRowCount(sizeof($documents));
            return true;
        }

        $detail = is_array($data)
            ? ($data['message'] ?? $data['mesaj'] ?? $data['hata'] ?? json_encode($data, JSON_UNESCAPED_UNICODE))
            : (is_scalar($data) ? (string) $data : json_encode($data, JSON_UNESCAPED_UNICODE));

        throw new ApiException(
            'SMS ile imzalama başarısız: ' . ($detail ?: 'GİB boş cevap döndü.'),
            $requestPayload,
            $response
        );
    }

    /**
     * createDraft
     */
    public function createDraft(ModelInterface|array $data): bool
    {
        $model = $data instanceof ModelInterface ? $data : null;
        if ($model) {
            try {
                $data = $model->export();
            } catch (\Throwable $e) {
                throw new DraftPreflightException(
                    'Taslak verisi GIB istegi gonderilmeden once hazirlanamadi.',
                    null,
                    null,
                    0,
                    $e instanceof \Exception ? $e : null
                );
            }
        }

        $isInvoiceCreate = $this->documentType === DocumentType::Invoice
            && empty($data['belgeNumarasi'] ?? '');

        $creationLock = null;
        $knownInvoiceUuids = [];

        // GIB generates a new invoice UUID on the server. Do not leave the
        // locally generated model UUID visible as if the portal accepted it.
        if ($isInvoiceCreate) {
            $data['faturaUuid'] = '';
            unset($data['ettn']);
            $this->setLastId('');
            $this->draftCorrelationDiagnostic = '';
            if ($model && property_exists($model, 'uuid')) {
                $model->uuid = '';
            }

            $recipientIdentity = preg_replace('/\s+/u', '', trim((string) ($data['vknTckn'] ?? ''))) ?? '';
            if (preg_match('/^(?:[0-9]{10}|[0-9]{11})$/', $recipientIdentity) !== 1) {
                throw new DraftPreflightException(
                    'Fatura alici VKN/TCKN bilgisi eksik veya gecersiz; GIB taslak istegi gonderilmedi.',
                    $data
                );
            }
            $data['vknTckn'] = $recipientIdentity;

            $creationLock = $this->acquireDraftCreationLock();
            try {
                $knownInvoiceUuids = $this->snapshotInvoiceUuids($data);
            } catch (\Throwable $e) {
                $this->releaseDraftCreationLock($creationLock);
                if ($e instanceof DraftPreflightException) {
                    throw $e;
                }
                throw new DraftPreflightException(
                    'GIB taslak on kontrolu tamamlanamadi; olusturma istegi gonderilmedi.',
                    $data,
                    null,
                    0,
                    $e instanceof \Exception ? $e : null
                );
            }
        }

        $requestPath = match ($this->documentType) {
            DocumentType::Invoice             => ['EARSIV_PORTAL_FATURA_OLUSTUR', 'RG_BASITFATURA'],
            DocumentType::ProducerReceipt     => ['EARSIV_PORTAL_MUSTAHSIL_OLUSTUR', 'RG_MUSTAHSIL'],
            DocumentType::SelfEmployedReceipt => ['EARSIV_PORTAL_SERBEST_MESLEK_MAKBUZU_OLUSTUR', 'RG_SERBEST'],
        };

        try {
            $response = $this->sendDraftCreationRequest($requestPath, $data);
            $responseData = $response->get('data');
            $responseMessage = is_scalar($responseData)
                ? (string) $responseData
                : (string) json_encode($responseData, JSON_UNESCAPED_UNICODE);
            $primaryMessage = $this->draftResponsePrimaryMessage($responseData);

            // Only documented/top-level result paths may supply the created UUID.
            // A UUID hidden in metadata next to success=false is conflicting
            // evidence, never a safe rejection or a safe success.
            $createdUuid = $isInvoiceCreate ? $this->extractDraftUuid($responseData) : '';
            $explicitStatus = $this->draftResponseExplicitStatus($responseData);
            $primaryReportsSuccess = preg_match('/ba[sş]ar[ıi]yla/iu', $primaryMessage) === 1;
            $primaryReportsRejection = $this->draftMessageExplicitlyRejected($primaryMessage);
            if ($explicitStatus === 'conflict'
                || ($primaryReportsSuccess && $primaryReportsRejection)
                || ($explicitStatus === 'rejected'
                    && ($this->containsAnyDraftUuid($responseData) || $primaryReportsSuccess))
                || ($explicitStatus === 'success' && $primaryReportsRejection)) {
                throw new DraftCorrelationException(
                    'GIB taslak yaniti birbiriyle celisen durum/UUID bilgileri iceriyor. '
                    . 'Ayni faturayi tekrar gondermeyin; GIB taslaklarini kontrol edin.',
                    $data,
                    $response
                );
            }

            $responseReportsSuccess = $explicitStatus === 'success'
                || $createdUuid !== ''
                || $primaryReportsSuccess;
            if (!$responseReportsSuccess) {
                if ($this->draftResponseExplicitlyRejected($responseData, $primaryMessage)) {
                    throw new DraftRejectedException($responseMessage, $data, $response);
                }
                throw new DraftCorrelationException(
                    'GIB taslak olusturma yaniti kesin olarak basarili veya reddedilmis diye siniflandirilamadi. '
                    . 'Ayni faturayi tekrar gondermeyin; GIB taslaklarini kontrol edin.',
                    $data,
                    $response
                );
            }

            if ($isInvoiceCreate) {
                try {
                    if ($createdUuid !== '') {
                        if (!$this->verifyCreatedInvoiceUuid($createdUuid, $knownInvoiceUuids, $data)) {
                            $diagnostic = $this->draftCorrelationDiagnostic !== ''
                                ? ' Teknik neden: ' . $this->draftCorrelationDiagnostic
                                : '';
                            throw new DraftCorrelationException(
                                'GIB yanitindaki UUID yeni taslak ve fatura verileriyle dogrulanamadi. '
                                . 'Ayni faturayi tekrar gondermeyin; GIB taslaklarini kontrol edin.'
                                . $diagnostic,
                                $data,
                                $response
                            );
                        }
                    } else {
                        $createdUuid = $this->resolveCreatedInvoiceUuid($knownInvoiceUuids, $data);
                    }
                    if ($createdUuid === '') {
                        $diagnostic = $this->draftCorrelationDiagnostic !== ''
                            ? ' Teknik neden: ' . $this->draftCorrelationDiagnostic
                            : '';
                        throw new DraftCorrelationException(
                            'GIB taslagi olusturdu ancak sunucu UUID\'si guvenle eslestirilemedi. '
                            . 'Ayni faturayi tekrar gondermeyin; GIB taslaklarini kontrol edin.'
                            . $diagnostic,
                            $data,
                            $response
                        );
                    }

                    $this->setLastId($createdUuid);
                    if ($model && property_exists($model, 'uuid')) {
                        $model->uuid = $createdUuid;
                    }
                } catch (DraftCorrelationException $e) {
                    throw $e;
                } catch (\Throwable $e) {
                    throw new DraftCorrelationException(
                        'GIB taslak olusturma istegini kabul etti ancak sunucu UUID\'si okunurken hata olustu. '
                        . 'Ayni faturayi tekrar gondermeyin; GIB taslaklarini kontrol edin.',
                        $data,
                        $response,
                        0,
                        $e instanceof \Exception ? $e : null
                    );
                }
            } elseif ($model) {
                $this->setLastId($model->getUuid());
            }
        } finally {
            if ($creationLock !== null) {
                $this->releaseDraftCreationLock($creationLock);
            }
        }

        return true;
    }

    protected function draftResponseExplicitlyRejected(mixed $responseData, string $responseMessage): bool
    {
        if ($this->draftResponseExplicitStatus($responseData) === 'rejected') return true;
        return $this->draftMessageExplicitlyRejected($responseMessage);
    }

    protected function draftMessageExplicitlyRejected(string $responseMessage): bool
    {
        return preg_match(
            '/(?:olu[sş]turulamad[ıi]|kaydedilemedi|ba[sş]ar[ıi]s[ıi]z|reddedildi|'
                . 'i[sş]lem\s+yap[ıi]lamad[ıi])/iu',
            $responseMessage
        ) === 1;
    }

    /** @return 'success'|'rejected'|'conflict'|'unknown' */
    protected function draftResponseExplicitStatus(mixed $responseData): string
    {
        if (is_string($responseData)) {
            $decoded = json_decode($responseData, true);
            if (is_array($decoded)) $responseData = $decoded;
        }
        if (is_object($responseData)) $responseData = get_object_vars($responseData);
        if (!is_array($responseData)) return 'unknown';

        $statuses = [];
        foreach (['success', 'basarili', 'sonuc'] as $flag) {
            if (!array_key_exists($flag, $responseData)) continue;
            $value = $responseData[$flag];
            $normalized = match (true) {
                $value === true, $value === 1, $value === '1' => true,
                $value === false, $value === 0, $value === '0' => false,
                is_string($value) && in_array(strtolower(trim($value)), ['true', 'yes'], true) => true,
                is_string($value) && in_array(strtolower(trim($value)), ['false', 'no'], true) => false,
                default => null,
            };
            if ($normalized !== null) $statuses[$normalized ? 'success' : 'rejected'] = true;
        }
        if (count($statuses) > 1) return 'conflict';
        return (string) (array_key_first($statuses) ?? 'unknown');
    }

    protected function draftResponsePrimaryMessage(mixed $responseData): string
    {
        if (is_string($responseData)) {
            $decoded = json_decode($responseData, true);
            if (!is_array($decoded)) return $responseData;
            $responseData = $decoded;
        }
        if (is_object($responseData)) $responseData = get_object_vars($responseData);
        if (!is_array($responseData)) {
            return is_scalar($responseData) ? (string) $responseData : '';
        }
        foreach (['message', 'mesaj', 'hata', 'error', 'aciklama'] as $key) {
            if (isset($responseData[$key]) && is_scalar($responseData[$key])) {
                return (string) $responseData[$key];
            }
        }
        return '';
    }

    /** @return resource */
    protected function acquireDraftCreationLock(): mixed
    {
        $lockName = hash('sha256', implode('|', [
            $this->getPortalBaseUrl(),
            (string) $this->username,
            $this->documentType->value,
        ]));
        $path = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR)
            . DIRECTORY_SEPARATOR . 'mlevent-fatura-create-' . $lockName . '.lock';
        $handle = @fopen($path, 'c');
        if ($handle === false) {
            throw new DraftPreflightException(
                'GIB taslak olusturma kilidi acilamadi; istek gonderilmeden islem durduruldu.'
            );
        }

        $deadline = microtime(true) + 15.0;
        do {
            if (@flock($handle, LOCK_EX | LOCK_NB)) {
                return $handle;
            }
            usleep(50000);
        } while (microtime(true) < $deadline);

        @fclose($handle);
        throw new DraftPreflightException(
            'Baska bir GIB taslak olusturma islemi devam ediyor; istek gonderilmeden islem durduruldu.'
        );
    }

    /** @param resource $handle */
    protected function releaseDraftCreationLock(mixed $handle): void
    {
        if (is_resource($handle)) {
            @flock($handle, LOCK_UN);
            @fclose($handle);
        }
    }

    protected function sendDraftCreationRequest(array $requestPath, array $data): Client
    {
        return new Client(
            $this->getGateway('dispatch'),
            $this->setParams($requestPath, $data)
        );
    }

    /**
     * Read summaries without applying mutable fluent query filters. Correlation
     * must not depend on an earlier find/only/limit call on the same instance.
     */
    protected function listDocumentSummaries(string $startDate, string $endDate): array
    {
        $response = new Client($this->getGateway('dispatch'),
            $this->setParams(['EARSIV_PORTAL_TASLAKLARI_GETIR', 'RG_TASLAKLAR'], [
                'baslangic' => $startDate,
                'bitis'     => $endDate,
                'hangiTip'  => $this->testMode ? Type::eArsivDiger : Type::eArsivFatura,
            ])
        );
        $documents = $response->get('data');
        if (!is_array($documents)) {
            throw new RuntimeException('GIB taslak listesi beklenen dizi formatinda degil.');
        }
        return $documents;
    }

    /** @return array<string, true> */
    protected function snapshotInvoiceUuids(array $payload): array
    {
        $date = $this->invoicePayloadDate($payload);
        $known = [];
        foreach ($this->listDocumentSummaries($date, $date) as $document) {
            if (!is_array($document)) {
                throw new DraftPreflightException('GIB taslak on kontrolunde gecersiz belge ozeti alindi.');
            }
            $uuid = trim((string) ($document['ettn'] ?? ''));
            if ($uuid === '' || !Uuid::isValid($uuid)) {
                throw new DraftPreflightException('GIB taslak on kontrolunde gecerli UUID bulunamadi.');
            }
            $known[strtolower($uuid)] = true;
        }
        return $known;
    }

    protected function invoicePayloadDate(array $payload): string
    {
        $date = trim((string) ($payload['faturaTarihi'] ?? $payload['belgeTarihi'] ?? ''));
        return FormatValidator::date($date) ? $date : curdate('d/m/Y');
    }

    protected function extractDraftUuid(mixed $responseData): string
    {
        if (is_string($responseData)) {
            $direct = trim($responseData);
            if (Uuid::isValid($direct)) {
                return $direct;
            }
            $decoded = json_decode($responseData, true);
            if (is_array($decoded)) {
                $responseData = $decoded;
            }
        }
        if (is_object($responseData)) {
            $responseData = get_object_vars($responseData);
        }
        if (!is_array($responseData)) {
            return '';
        }
        foreach (['ettn', 'faturaUuid', 'uuid'] as $key) {
            $candidate = trim((string) ($responseData[$key] ?? ''));
            if ($candidate !== '' && Uuid::isValid($candidate)) {
                return $candidate;
            }
        }
        // The portal has used a top-level "result" envelope. Do not recursively
        // inspect arbitrary metadata: it may contain an old/unrelated UUID.
        foreach (['result', 'document', 'invoice'] as $wrapper) {
            $value = $responseData[$wrapper] ?? null;
            if (is_object($value)) $value = get_object_vars($value);
            if (!is_array($value)) continue;
            foreach (['ettn', 'faturaUuid', 'uuid'] as $key) {
                $candidate = trim((string) ($value[$key] ?? ''));
                if ($candidate !== '' && Uuid::isValid($candidate)) {
                    return $candidate;
                }
            }
        }
        return '';
    }

    protected function containsAnyDraftUuid(mixed $responseData): bool
    {
        if (is_string($responseData)) {
            if (Uuid::isValid(trim($responseData))) return true;
            $decoded = json_decode($responseData, true);
            if (is_array($decoded)) $responseData = $decoded;
        }
        if (is_object($responseData)) $responseData = get_object_vars($responseData);
        if (!is_array($responseData)) return false;
        foreach ($responseData as $key => $value) {
            if (in_array((string) $key, ['ettn', 'faturaUuid', 'uuid'], true)
                && is_scalar($value) && Uuid::isValid(trim((string) $value))) {
                return true;
            }
            if ((is_array($value) || is_object($value)) && $this->containsAnyDraftUuid($value)) {
                return true;
            }
        }
        return false;
    }

    /** @param array<string, true> $knownInvoiceUuids */
    protected function verifyCreatedInvoiceUuid(string $uuid, array $knownInvoiceUuids, array $payload): bool
    {
        $uuid = trim($uuid);
        $uuidKey = strtolower($uuid);
        if (!Uuid::isValid($uuid) || isset($knownInvoiceUuids[$uuidKey])) {
            $this->draftCorrelationDiagnostic = 'GIB yanitindaki UUID yeni bir taslaga ait degil.';
            return false;
        }

        $date = $this->invoicePayloadDate($payload);
        $visibleOnPreviousRead = false;
        $sawExactUuid = false;
        $sawListFailure = false;
        $sawDuplicateUuid = false;

        for ($attempt = 0; $attempt < $this->draftVisibilityAttemptCount(); $attempt++) {
            $this->waitForDraftVisibility($attempt);
            try {
                $summaries = $this->listDocumentSummaries($date, $date);
            } catch (\Throwable) {
                $sawListFailure = true;
                $visibleOnPreviousRead = false;
                continue;
            }

            $matchingSummaries = [];
            foreach ($summaries as $summary) {
                if (!is_array($summary)) {
                    $this->draftCorrelationDiagnostic = 'GIB yeni taslak listesinde gecersiz belge ozeti dondu.';
                    return false;
                }
                $summaryUuid = trim((string) ($summary['ettn'] ?? ''));
                if ($summaryUuid === '' || !Uuid::isValid($summaryUuid)) {
                    $this->draftCorrelationDiagnostic = 'GIB yeni taslak listesinde gecerli UUID bulunamadi.';
                    return false;
                }
                if (strcasecmp($summaryUuid, $uuid) === 0) {
                    $matchingSummaries[] = $summary;
                }
            }

            if (count($matchingSummaries) !== 1) {
                if (count($matchingSummaries) > 1) $sawDuplicateUuid = true;
                $visibleOnPreviousRead = false;
                continue;
            }

            $sawExactUuid = true;
            if ($visibleOnPreviousRead) {
                // The allow-listed create response already binds this UUID to
                // the mutation. Pre-snapshot absence plus exact, unique presence
                // in two consecutive same-date lists is sufficient; do not make
                // this authoritative path depend on the lagging edit-detail API.
                return true;
            }
            $visibleOnPreviousRead = true;
        }

        $this->draftCorrelationDiagnostic = match (true) {
            $sawDuplicateUuid => 'GIB yanitindaki UUID taslak listesinde tekil degildi.',
            !$sawExactUuid && $sawListFailure =>
                'GIB taslak listesi kararli bicimde okunamadi veya yanit UUID\'sini gostermedi.',
            !$sawExactUuid => 'GIB yanitindaki UUID ayrilan gorunurluk penceresinde listelenmedi.',
            default => 'GIB yanitindaki UUID iki ardisik liste sorgusunda kararli gorunmedi.',
        };
        return false;
    }

    /** @param array<string, true> $knownInvoiceUuids */
    protected function resolveCreatedInvoiceUuid(array $knownInvoiceUuids, array $payload): string
    {
        $date = $this->invoicePayloadDate($payload);
        $stableCandidate = '';
        $sawNewCandidate = false;
        $sawUnresolved = false;
        $sawWeakCandidate = false;
        $sawMismatch = false;
        $sawListFailure = false;
        $correlationCache = [];

        for ($attempt = 0; $attempt < $this->draftVisibilityAttemptCount(); $attempt++) {
            $this->waitForDraftVisibility($attempt);
            $strong = [];
            $weak = [];
            $newCandidateCount = 0;
            $hasUnresolvedNewCandidate = false;
            try {
                $summaries = $this->listDocumentSummaries($date, $date);
            } catch (\Throwable) {
                $sawListFailure = true;
                $stableCandidate = '';
                continue;
            }
            $seenNewUuids = [];
            foreach ($summaries as $summary) {
                if (!is_array($summary)) {
                    throw new DraftCorrelationException('GIB yeni taslak listesinde gecersiz belge ozeti dondu.');
                }
                $uuid = trim((string) ($summary['ettn'] ?? ''));
                if ($uuid === '' || !Uuid::isValid($uuid)) {
                    throw new DraftCorrelationException('GIB yeni taslak listesinde gecerli UUID bulunamadi.');
                }
                $uuidKey = strtolower($uuid);
                if (isset($knownInvoiceUuids[$uuidKey])) {
                    continue;
                }
                if (isset($seenNewUuids[$uuidKey])) {
                    throw new DraftCorrelationException(
                        'GIB yeni taslak listesinde ayni UUID birden fazla kez dondu.'
                    );
                }
                $seenNewUuids[$uuidKey] = true;
                $newCandidateCount++;
                $sawNewCandidate = true;

                $approval = $this->normalizeInvoiceApprovalStatus($summary['onayDurumu'] ?? null);
                $cacheKey = $uuidKey . ':' . $approval;
                $cached = $correlationCache[$cacheKey] ?? null;
                if (is_array($cached)
                    && in_array($cached['status'], ['mismatch', 'unresolved'], true)
                    && $attempt - (int) $cached['attempt'] < 2) {
                    $status = (string) $cached['status'];
                } else {
                    $status = $this->invoiceCandidateCorrelationStatus($uuid, $summary, $payload);
                    // A positive candidate is independently re-read before it
                    // can become stable. Negative/unresolved reads are retried
                    // every other list attempt to bound provider call volume.
                    $correlationCache[$cacheKey] = [
                        'status' => $status,
                        'attempt' => $attempt,
                    ];
                }
                if ($status === 'unresolved') {
                    $hasUnresolvedNewCandidate = true;
                    $sawUnresolved = true;
                } elseif ($status === 'strong') {
                    $strong[$uuid] = true;
                } elseif ($status === 'weak_missing_order') {
                    $weak[$uuid] = true;
                    $sawWeakCandidate = true;
                } else {
                    $sawMismatch = true;
                }
            }

            if (count($strong) > 1 || (count($strong) === 1 && count($weak) > 0)) {
                throw new DraftCorrelationException(
                    'GIB ayni fatura verileriyle birden fazla yeni taslak dondurdu; UUID eslestirmesi belirsiz.'
                );
            }
            if ($hasUnresolvedNewCandidate) {
                $stableCandidate = '';
                continue;
            }
            $candidate = '';
            $candidateStrength = '';
            if (count($strong) === 1) {
                $candidate = (string) array_key_first($strong);
                $candidateStrength = 'strong';
            } elseif (count($weak) === 1 && $newCandidateCount === 1) {
                // GIB sometimes omits siparisNumarasi from a just-created draft.
                // Accept the core match only when it is the sole post-snapshot UUID.
                $candidate = (string) array_key_first($weak);
                $candidateStrength = 'weak_missing_order';
            }
            $stableKey = $candidate !== '' ? $candidateStrength . ':' . strtolower($candidate) : '';
            if ($candidate !== '' && hash_equals($stableCandidate, $stableKey)) {
                return $candidate;
            }
            $stableCandidate = $stableKey;
        }

        $this->draftCorrelationDiagnostic = match (true) {
            !$sawNewCandidate && $sawListFailure =>
                'GIB taslak listesi ayrilan gorunurluk penceresinde kararli bicimde okunamadi.',
            !$sawNewCandidate => 'Yeni taslak UUID ayrilan gorunurluk penceresinde listelenmedi.',
            $sawUnresolved => 'Yeni taslak bulundu ancak gerekli detay alanlari guvenle okunamadi.',
            $sawWeakCandidate => 'Yeni taslakta siparis numarasi yoktu ve aday tekil olarak kanitlanamadi.',
            $sawMismatch => 'Yeni taslak fatura tarih/alici/tutar/siparis bilgileriyle eslesmedi.',
            default => 'Yeni taslak iki ardisik sorguda kararli bir aday olarak gorunmedi.',
        };
        return '';
    }

    protected function invoiceDocumentHasCorrelationEvidence(array $document, array $payload): bool
    {
        return $this->invoiceDocumentCorrelationStatus($document, $payload) !== 'unresolved';
    }

    protected function draftVisibilityAttemptCount(): int
    {
        return 12;
    }

    protected function waitForDraftVisibility(int $attempt): void
    {
        // Total default wait: 11.25 seconds. A list-derived UUID still has to
        // remain the same on two consecutive reads before it is accepted.
        usleep($attempt === 0 ? 250000 : 1000000);
    }

    protected function invoiceDocumentMatchesPayload(array $document, array $payload): bool
    {
        return in_array(
            $this->invoiceDocumentCorrelationStatus($document, $payload),
            ['strong', 'weak_missing_order'],
            true
        );
    }

    /** @return 'strong'|'weak_missing_order'|'mismatch'|'unresolved' */
    protected function invoiceDocumentCorrelationStatus(array $document, array $payload): string
    {
        return $this->invoiceCorrelationStatusFromData(
            $this->invoiceDocumentCorrelationData($document),
            $payload
        );
    }

    /**
     * @param array{date:string,recipient:string,total:float,order:string}|null $actual
     * @return 'strong'|'weak_missing_order'|'mismatch'|'unresolved'
     */
    protected function invoiceCorrelationStatusFromData(?array $actual, array $payload): string
    {
        if ($actual === null) return 'unresolved';

        $expectedDate = $this->invoicePayloadDate($payload);
        $actualDate = $actual['date'];
        if ($actualDate === '' || !hash_equals($expectedDate, $actualDate)) {
            return 'mismatch';
        }

        $expectedRecipient = preg_replace('/\s+/u', '', trim((string) ($payload['vknTckn'] ?? ''))) ?? '';
        $actualRecipient = $actual['recipient'];
        if ($expectedRecipient === '' || $actualRecipient === '' || !hash_equals($expectedRecipient, $actualRecipient)) {
            return 'mismatch';
        }

        $expectedTotal = $this->normalizeInvoiceAmount(
            $payload['odenecekTutar'] ?? $payload['vergilerDahilToplamTutar'] ?? null
        );
        $actualTotal = $actual['total'];
        if ($expectedTotal === null || $actualTotal === null || abs($expectedTotal - $actualTotal) > 0.001) {
            return 'mismatch';
        }

        $expectedOrder = trim((string) ($payload['siparisNumarasi'] ?? ''));
        $actualOrder = $actual['order'];
        if ($expectedOrder !== '') {
            if ($actualOrder === '') return 'weak_missing_order';
            if (!hash_equals($expectedOrder, $actualOrder)) return 'mismatch';
        }

        return 'strong';
    }

    /**
     * Prefer the structured read-only detail. HTML is used only when the GIB
     * edit-detail request fails or omits required fields. An invalid/conflicting
     * structured value is a mismatch and can never be overridden by HTML.
     *
     * @return 'strong'|'weak_missing_order'|'mismatch'|'unresolved'
     */
    protected function invoiceCandidateCorrelationStatus(
        string $uuid,
        array $summary,
        array $payload
    ): string {
        try {
            $document = $this->getDocument($uuid);
            $structuredStatus = $this->invoiceDocumentCorrelationStatus($document, $payload);
            if ($structuredStatus !== 'unresolved') return $structuredStatus;
            if ($this->invoiceDocumentHasCorrelationConflict($document)) return 'mismatch';
        } catch (\Throwable) {
            // Newer GIB documents can be listed and rendered while the legacy
            // edit-detail command rejects them. Continue with a read-only view.
        }

        $approval = $this->normalizeInvoiceApprovalStatus($summary['onayDurumu'] ?? null);
        if (!in_array($approval, ['signed', 'unsigned'], true)) return 'unresolved';

        try {
            $html = $this->getHtml($uuid, $approval === 'signed');
        } catch (\Throwable) {
            return 'unresolved';
        }
        if (!is_string($html)) return 'unresolved';

        return $this->invoiceHtmlCorrelationStatus($html, $uuid, $payload);
    }

    /** @return 'strong'|'weak_missing_order'|'mismatch'|'unresolved' */
    protected function invoiceHtmlCorrelationStatus(
        string $html,
        string $expectedUuid,
        array $payload
    ): string {
        $actual = $this->invoiceHtmlCorrelationData($html);
        if ($actual === null) return 'unresolved';
        if (!Uuid::isValid($expectedUuid)
            || !hash_equals(strtolower($expectedUuid), strtolower($actual['uuid']))) {
            return 'mismatch';
        }

        return $this->invoiceCorrelationStatusFromData($actual, $payload);
    }

    /**
     * Parse only GIB's machine-readable QR payload and the dedicated dispatch
     * table. No scripts, styles, free-form notes or product text are searched.
     *
     * @return array{uuid:string,date:string,recipient:string,total:float,order:string}|null
     */
    protected function invoiceHtmlCorrelationData(string $html): ?array
    {
        if ($html === ''
            || strlen($html) > 1048576
            || str_contains($html, "\0")
            || !mb_check_encoding($html, 'UTF-8')
            || !class_exists(\DOMDocument::class)) {
            return null;
        }

        $previousErrorMode = libxml_use_internal_errors(true);
        try {
            $document = new \DOMDocument();
            $loaded = $document->loadHTML(
                '<?xml encoding="UTF-8">' . $html,
                LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_COMPACT
            );
            if (!$loaded) return null;
            $xpath = new \DOMXPath($document);

            $qrNodes = $xpath->query("//div[@id='qrvalue']");
            if ($qrNodes === false || $qrNodes->length !== 1) return null;
            $qrNode = $qrNodes->item(0);
            if ($qrNode === null) return null;
            foreach ($qrNode->childNodes as $childNode) {
                if (!in_array($childNode->nodeType, [XML_TEXT_NODE, XML_CDATA_SECTION_NODE], true)) {
                    return null;
                }
            }
            $qrJson = trim((string) $qrNode->textContent);
            if ($qrJson === '') return null;
            if (preg_match('/"[^"\r\n]*\\\\u[0-9a-f]{4}[^"\r\n]*"\s*:/i', $qrJson) === 1) {
                return null;
            }

            foreach (['ettn', 'avkntckn', 'tarih', 'odenecek'] as $requiredKey) {
                $matches = [];
                $count = preg_match_all(
                    '/"' . preg_quote($requiredKey, '/') . '"\s*:/',
                    $qrJson,
                    $matches
                );
                if ($count !== 1) return null;
            }

            try {
                $qr = json_decode($qrJson, true, 16, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                return null;
            }
            if (!is_array($qr)
                || !is_string($qr['ettn'] ?? null)
                || !is_string($qr['avkntckn'] ?? null)
                || !is_string($qr['tarih'] ?? null)
                || !is_string($qr['odenecek'] ?? null)) {
                return null;
            }

            $uuid = trim($qr['ettn']);
            if (!Uuid::isValid($uuid)) return null;

            $recipient = preg_replace('/[\p{Z}\s]+/u', '', trim($qr['avkntckn'])) ?? '';
            if (preg_match('/^(?:[0-9]{10}|[0-9]{11})$/', $recipient) !== 1) return null;

            if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', trim($qr['tarih']), $dateParts) !== 1
                || !checkdate((int) $dateParts[2], (int) $dateParts[3], (int) $dateParts[1])) {
                return null;
            }
            $date = sprintf('%02d/%02d/%04d', $dateParts[3], $dateParts[2], $dateParts[1]);

            $amountText = trim($qr['odenecek']);
            if (preg_match('/^\d{1,15}(?:\.\d{1,2})?$/', $amountText) !== 1) return null;
            $total = (float) $amountText;
            if (!is_finite($total) || $total < 0) return null;

            $order = '';
            $dispatchTables = $xpath->query("//table[@id='despatchTable']");
            if ($dispatchTables === false || $dispatchTables->length > 1) return null;
            if ($dispatchTables->length === 1) {
                $orderRows = 0;
                $rows = $xpath->query('.//tr', $dispatchTables->item(0));
                if ($rows === false) return null;
                foreach ($rows as $row) {
                    $cells = $xpath->query('./td', $row);
                    if ($cells === false || $cells->length !== 2) continue;
                    $label = $this->normalizeInvoiceHtmlCell((string) $cells->item(0)?->textContent);
                    $label = $this->normalizeInvoiceHtmlLabel($label);
                    if (!in_array($label, ['siparis no', 'siparis numarasi'], true)) continue;

                    $orderRows++;
                    if ($orderRows > 1) return null;
                    $order = $this->normalizeInvoiceHtmlCell((string) $cells->item(1)?->textContent);
                    if ($order === '' || strlen($order) > 128
                        || preg_match('/[\p{Cc}]/u', $order) === 1) {
                        return null;
                    }
                }
            }

            return [
                'uuid' => $uuid,
                'date' => $date,
                'recipient' => $recipient,
                'total' => round($total, 2),
                'order' => $order,
            ];
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previousErrorMode);
        }
    }

    protected function normalizeInvoiceHtmlCell(string $value): string
    {
        return trim(preg_replace('/[\p{Z}\s]+/u', ' ', $value) ?? '');
    }

    protected function normalizeInvoiceHtmlLabel(string $value): string
    {
        $value = mb_strtolower($value, 'UTF-8');
        $value = strtr($value, [
            "\u{0131}" => 'i', "\u{015F}" => 's', "\u{011F}" => 'g',
            "\u{00FC}" => 'u', "\u{00F6}" => 'o', "\u{00E7}" => 'c',
            "\u{0307}" => '',
        ]);
        return trim(preg_replace('/[^a-z0-9]+/', ' ', $value) ?? '');
    }

    /** @return array{date:string,recipient:string,total:float,order:string}|null */
    protected function invoiceDocumentCorrelationData(array $document): ?array
    {
        $fields = $this->invoiceDocumentCorrelationFields($document);
        $date = $fields['date'];
        $recipient = $fields['recipient'];
        $total = $fields['total'];
        $order = $fields['order'];

        if ($date['state'] !== 'valid' || $recipient['state'] !== 'valid' || $total['state'] !== 'valid') {
            return null;
        }
        if ($order['state'] === 'conflict') return null;

        return [
            'date' => (string) $date['value'],
            'recipient' => (string) $recipient['value'],
            'total' => (float) $total['value'],
            'order' => $order['state'] === 'valid' ? (string) $order['value'] : '',
        ];
    }

    protected function invoiceDocumentHasCorrelationConflict(array $document): bool
    {
        foreach ($this->invoiceDocumentCorrelationFields($document) as $field) {
            if ($field['state'] === 'conflict') return true;
        }
        return false;
    }

    /**
     * @return array{
     *   date:array{state:'valid'|'missing'|'conflict',value:mixed},
     *   recipient:array{state:'valid'|'missing'|'conflict',value:mixed},
     *   total:array{state:'valid'|'missing'|'conflict',value:mixed},
     *   order:array{state:'valid'|'missing'|'conflict',value:mixed}
     * }
     */
    protected function invoiceDocumentCorrelationFields(array $document): array
    {
        $date = $this->normalizedInvoiceDocumentField(
            $document,
            ['faturaTarihi', 'belgeTarihi'],
            static function (mixed $value): ?string {
                $value = trim((string) $value);
                return FormatValidator::date($value) ? $value : null;
            }
        );
        $recipient = $this->normalizedInvoiceDocumentField(
            $document,
            ['vknTckn', 'aliciVknTckn'],
            static function (mixed $value): ?string {
                $value = preg_replace('/\s+/u', '', trim((string) $value)) ?? '';
                return preg_match('/^(?:[0-9]{10}|[0-9]{11})$/', $value) === 1 ? $value : null;
            }
        );
        $total = $this->normalizedInvoiceDocumentField(
            $document,
            ['odenecekTutar', 'vergilerDahilToplamTutar'],
            function (mixed $value): ?string {
                $amount = $this->normalizeInvoiceAmount($value);
                return $amount === null ? null : number_format($amount, 2, '.', '');
            }
        );
        $order = $this->normalizedInvoiceDocumentField(
            $document,
            ['siparisNumarasi'],
            static function (mixed $value): ?string {
                $value = trim((string) $value);
                return $value !== '' ? $value : null;
            }
        );

        return [
            'date' => $date,
            'recipient' => $recipient,
            'total' => $total,
            'order' => $order,
        ];
    }

    /**
     * Read only allow-listed root/one-level wrapper fields. Empty primary aliases
     * do not mask populated fallback aliases; arbitrary nested metadata is ignored.
     *
     * @return array{state:'valid'|'missing'|'conflict',value:mixed}
     */
    protected function normalizedInvoiceDocumentField(
        array $document,
        array $keys,
        callable $normalizer
    ): array {
        $sources = [$document];
        foreach (['data', 'result', 'document', 'invoice'] as $wrapper) {
            $value = $document[$wrapper] ?? null;
            if (is_object($value)) $value = get_object_vars($value);
            if (is_array($value)) $sources[] = $value;
        }

        $values = [];
        $invalid = false;
        foreach ($keys as $key) {
            foreach ($sources as $source) {
                if (!array_key_exists($key, $source) || $source[$key] === null) continue;
                if (!is_scalar($source[$key])) {
                    $invalid = true;
                    continue;
                }
                if (trim((string) $source[$key]) === '') continue;
                $normalized = $normalizer($source[$key]);
                if ($normalized === null || $normalized === '') {
                    $invalid = true;
                    continue;
                }
                $values[(string) $normalized] = $normalized;
            }
        }
        if ($invalid || count($values) > 1) {
            return ['state' => 'conflict', 'value' => null];
        }
        if (count($values) === 1) {
            return ['state' => 'valid', 'value' => array_values($values)[0]];
        }
        return ['state' => 'missing', 'value' => null];
    }

    protected function normalizeInvoiceAmount(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return is_finite((float) $value) ? round((float) $value, 2) : null;
        }
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        $normalized = str_replace([' ', "\u{00A0}"], '', trim($value));
        if (str_contains($normalized, ',') && str_contains($normalized, '.')) {
            $normalized = strrpos($normalized, ',') > strrpos($normalized, '.')
                ? str_replace(['.', ','], ['', '.'], $normalized)
                : str_replace(',', '', $normalized);
        } elseif (str_contains($normalized, ',')) {
            $normalized = str_replace(',', '.', $normalized);
        }
        $normalized = preg_replace('/[^0-9.\-]/', '', $normalized) ?? '';
        if ($normalized === '' || !is_numeric($normalized)) {
            return null;
        }
        $amount = (float) $normalized;
        return is_finite($amount) ? round($amount, 2) : null;
    }

    /**
     * Read-only verification for adopting an already-created GIB invoice draft.
     * It never creates, updates, signs or deletes a remote document.
     *
     * @return array{uuid:string,signed:bool,status:'signed'|'unsigned',matchStrength:'strong'|'weak_missing_order'}
     */
    public function inspectInvoiceDraftForPayload(
        string $uuid,
        ModelInterface|array $data,
        bool $allowMissingOrder = false
    ): array
    {
        if ($this->documentType !== DocumentType::Invoice) {
            throw new InvalidArgumentException('Yalniz GIB fatura taslaklari uzlastirilabilir.');
        }
        $uuid = trim($uuid);
        if (!Uuid::isValid($uuid)) {
            throw new InvalidArgumentException('Uzlastirma UUID degeri gecersiz.', $uuid);
        }
        if ($data instanceof ModelInterface) {
            try {
                $data = $data->export();
            } catch (\Throwable $e) {
                throw new DraftPreflightException(
                    'Uzlastirma fatura verisi hazirlanamadi.',
                    null,
                    null,
                    0,
                    $e instanceof \Exception ? $e : null
                );
            }
        }

        $recipient = preg_replace('/\s+/u', '', trim((string) ($data['vknTckn'] ?? ''))) ?? '';
        if (preg_match('/^(?:[0-9]{10}|[0-9]{11})$/', $recipient) !== 1) {
            throw new DraftPreflightException('Uzlastirma icin alici VKN/TCKN bilgisi eksik veya gecersiz.');
        }

        $date = $this->invoicePayloadDate($data);
        $stable = '';
        $sawListFailure = false;
        $sawMissingSummary = false;
        $sawUnresolvedDetail = false;
        $attemptCount = min(6, $this->draftVisibilityAttemptCount());
        for ($attempt = 0; $attempt < $attemptCount; $attempt++) {
            if ($attempt > 0) $this->waitForDraftVisibility($attempt - 1);
            $matchingSummaries = [];
            try {
                $summaries = $this->listDocumentSummaries($date, $date);
            } catch (\Throwable) {
                $sawListFailure = true;
                $stable = '';
                continue;
            }
            foreach ($summaries as $summary) {
                if (!is_array($summary)) {
                    throw new DraftCorrelationException('GIB uzlastirma listesinde gecersiz belge ozeti dondu.');
                }
                $summaryUuid = trim((string) ($summary['ettn'] ?? ''));
                if ($summaryUuid === '' || !Uuid::isValid($summaryUuid)) {
                    throw new DraftCorrelationException('GIB uzlastirma listesinde gecersiz UUID ozeti dondu.');
                }
                if (strcasecmp($summaryUuid, $uuid) === 0) {
                    $matchingSummaries[] = $summary;
                }
            }
            if (count($matchingSummaries) > 1) {
                throw new DraftCorrelationException(
                    'Girilen UUID secilen fatura tarihinde GIB taslak listesinde tekil olarak bulunamadi.'
                );
            }
            if ($matchingSummaries === []) {
                $sawMissingSummary = true;
                $stable = '';
                continue;
            }

            $approval = $this->normalizeInvoiceApprovalStatus($matchingSummaries[0]['onayDurumu'] ?? null);
            if (!in_array($approval, ['signed', 'unsigned'], true)) {
                throw new DraftCorrelationException('GIB taslak onay durumu uzlastirma icin guvenli degil.');
            }

            $correlation = $this->invoiceCandidateCorrelationStatus(
                $uuid,
                $matchingSummaries[0],
                $data
            );
            if ($correlation === 'unresolved') {
                $sawUnresolvedDetail = true;
                $stable = '';
                continue;
            }
            $missingOrderAccepted = $allowMissingOrder && $correlation === 'weak_missing_order';
            if ($correlation !== 'strong' && !$missingOrderAccepted) {
                $reason = match ($correlation) {
                    'weak_missing_order' => 'GIB taslak detayinda siparis numarasi bulunamadi.',
                    default => 'GIB taslak detaylari tarih/alici/tutar/siparis bilgileriyle eslesmedi.',
                };
                throw new DraftCorrelationException($reason . ' Yerel kayit degistirilmedi.');
            }

            $state = strtolower($uuid) . ':' . $approval . ':' . $correlation;
            if ($stable !== '' && hash_equals($stable, $state)) {
                return [
                    'uuid' => $uuid,
                    'signed' => $approval === 'signed',
                    'status' => $approval,
                    'matchStrength' => $correlation,
                ];
            }
            $stable = $state;
        }

        $reason = match (true) {
            $sawUnresolvedDetail =>
                'GIB taslak detaylari yapilandirilmis veya HTML gorunumunden guvenle okunamadi.',
            $sawMissingSummary =>
                'Girilen UUID secilen fatura tarihinde GIB taslak listesinde bulunamadi.',
            $sawListFailure => 'GIB uzlastirma listesi ayrilan surede kararli bicimde okunamadi.',
            default => 'GIB taslak ozeti iki ardisik okumada kararli kalmadi.',
        };
        throw new DraftCorrelationException($reason . ' Yerel kayit degistirilmedi.');
    }

    /**
     * Find an already-created invoice without mutating GIB. This is used after
     * createDraft succeeded remotely but the UUID was not visible inside the
     * original request's correlation window.
     *
     * A candidate must remain the sole matching UUID in two consecutive reads.
     * Summaries are first narrowed by any available date/recipient/total/order
     * fields before the more expensive read-only detail/HTML verification.
     *
     * @return array{uuid:string,signed:bool,status:'signed'|'unsigned',matchStrength:'strong'|'weak_missing_order'}
     */
    public function findInvoiceDraftForPayload(
        ModelInterface|array $data,
        bool $allowMissingOrder = false
    ): array {
        if ($this->documentType !== DocumentType::Invoice) {
            throw new InvalidArgumentException('Yalniz GIB fatura taslaklari aranabilir.');
        }
        if ($data instanceof ModelInterface) {
            try {
                $data = $data->export();
            } catch (\Throwable $e) {
                throw new DraftPreflightException(
                    'Gecikmeli uzlastirma fatura verisi hazirlanamadi.',
                    null,
                    null,
                    0,
                    $e instanceof \Exception ? $e : null
                );
            }
        }

        $recipient = preg_replace('/\s+/u', '', trim((string) ($data['vknTckn'] ?? ''))) ?? '';
        if (preg_match('/^(?:[0-9]{10}|[0-9]{11})$/', $recipient) !== 1) {
            throw new DraftPreflightException('Gecikmeli uzlastirma icin alici VKN/TCKN bilgisi eksik veya gecersiz.');
        }
        if (trim((string) ($data['siparisNumarasi'] ?? '')) === '') {
            throw new DraftPreflightException('Gecikmeli uzlastirma icin siparis numarasi eksik.');
        }

        $date = $this->invoicePayloadDate($data);
        $stable = '';
        $sawListFailure = false;
        $sawPossibleUnreadableCandidate = false;
        $sawMatchingCandidate = false;
        $attemptCount = min(6, $this->draftVisibilityAttemptCount());

        for ($attempt = 0; $attempt < $attemptCount; $attempt++) {
            if ($attempt > 0) $this->waitForDraftVisibility($attempt - 1);
            try {
                $summaries = $this->listDocumentSummaries($date, $date);
            } catch (\Throwable) {
                $sawListFailure = true;
                $stable = '';
                continue;
            }

            $matches = [];
            $unresolvedPossibleCandidate = false;
            $seen = [];
            foreach ($summaries as $summary) {
                if (!is_array($summary)) {
                    throw new DraftCorrelationException('GIB gecikmeli uzlastirma listesinde gecersiz belge ozeti dondu.');
                }
                $uuid = strtolower(trim((string) ($summary['ettn'] ?? '')));
                if (!Uuid::isValid($uuid)) {
                    throw new DraftCorrelationException('GIB gecikmeli uzlastirma listesinde gecersiz UUID ozeti dondu.');
                }
                if (isset($seen[$uuid])) {
                    throw new DraftCorrelationException('GIB gecikmeli uzlastirma listesinde ayni UUID birden fazla kez dondu.');
                }
                $seen[$uuid] = true;

                if (!$this->invoiceSummaryMayMatchPayload($summary, $data)) {
                    continue;
                }

                $approval = $this->normalizeInvoiceApprovalStatus($summary['onayDurumu'] ?? null);
                if (!in_array($approval, ['signed', 'unsigned'], true)) {
                    $unresolvedPossibleCandidate = true;
                    continue;
                }

                $correlation = $this->invoiceCandidateCorrelationStatus($uuid, $summary, $data);
                $accepted = $correlation === 'strong'
                    || ($allowMissingOrder && $correlation === 'weak_missing_order');
                if ($accepted) {
                    $matches[$uuid] = [
                        'uuid' => $uuid,
                        'signed' => $approval === 'signed',
                        'status' => $approval,
                        'matchStrength' => $correlation,
                    ];
                    $sawMatchingCandidate = true;
                } elseif ($correlation === 'unresolved') {
                    $unresolvedPossibleCandidate = true;
                }
            }

            if (count($matches) > 1) {
                throw new DraftCorrelationException(
                    'GIB gecikmeli uzlastirmada ayni fatura verileriyle birden fazla taslak buldu; otomatik baglama yapilmadi.'
                );
            }
            if ($unresolvedPossibleCandidate) {
                $sawPossibleUnreadableCandidate = true;
                $stable = '';
                continue;
            }
            if ($matches === []) {
                $stable = '';
                continue;
            }

            $match = array_values($matches)[0];
            $state = $match['uuid'] . ':' . $match['status'] . ':' . $match['matchStrength'];
            if ($stable !== '' && hash_equals($stable, $state)) {
                return $match;
            }
            $stable = $state;
        }

        $reason = match (true) {
            $sawPossibleUnreadableCandidate =>
                'GIB listesinde olasi bir taslak bulundu ancak gerekli detaylar guvenle okunamadi.',
            $sawMatchingCandidate =>
                'Eslesen GIB taslagi iki ardisik sorguda kararli kalmadi.',
            $sawListFailure => 'GIB taslak listesi gecikmeli uzlastirma sirasinda kararli bicimde okunamadi.',
            default => 'Fatura tarih/alici/tutar/siparis bilgileriyle eslesen tekil GIB taslagi bulunamadi.',
        };
        throw new DraftCorrelationException($reason . ' Yerel kayit degistirilmedi.');
    }

    protected function invoiceSummaryMayMatchPayload(array $summary, array $payload): bool
    {
        $fields = $this->invoiceDocumentCorrelationFields($summary);
        $expected = [
            'date' => $this->invoicePayloadDate($payload),
            'recipient' => preg_replace('/\s+/u', '', trim((string) ($payload['vknTckn'] ?? ''))) ?? '',
            'total' => $this->normalizeInvoiceAmount(
                $payload['odenecekTutar'] ?? $payload['vergilerDahilToplamTutar'] ?? null
            ),
            'order' => trim((string) ($payload['siparisNumarasi'] ?? '')),
        ];

        foreach (['date', 'recipient', 'total', 'order'] as $field) {
            if ($fields[$field]['state'] === 'conflict') {
                // A conflicting summary cannot be proven unrelated without its
                // detail, so keep it as a possible candidate and fail closed if
                // that detail is unreadable.
                continue;
            }
            if ($fields[$field]['state'] !== 'valid') continue;
            $actual = $fields[$field]['value'];
            $expectedValue = $expected[$field];
            if ($field === 'total') {
                if ($expectedValue === null || abs((float) $actual - (float) $expectedValue) > 0.001) {
                    return false;
                }
            } elseif ((string) $expectedValue === '' || !hash_equals((string) $expectedValue, (string) $actual)) {
                return false;
            }
        }
        return true;
    }

    /** @return 'signed'|'unsigned'|'unknown' */
    protected function normalizeInvoiceApprovalStatus(mixed $value): string
    {
        if (!is_scalar($value)) return 'unknown';
        $status = mb_strtolower(trim((string) $value), 'UTF-8');
        $status = strtr($status, [
            'ı' => 'i', 'ş' => 's', 'ğ' => 'g', 'ü' => 'u', 'ö' => 'o', 'ç' => 'c',
        ]);
        return match ($status) {
            'onaylandi' => 'signed',
            'onaylanmadi' => 'unsigned',
            default => 'unknown',
        };
    }

    /**
     * deleteDraft
     */
    public function deleteDraft(array $documents, string $reason = 'Hatalı İşlem'): bool
    {
        $setToDelete = array_map(function ($uuid) {
            return [
                'belgeTuru' => $this->documentType->value,
                'ettn'      => $uuid,
            ];
        }, $this->setUuid($documents));

        $response = new Client($this->getGateway('dispatch'), 
            $this->setParams(['EARSIV_PORTAL_FATURA_SIL', 'RG_TASLAKLAR'], [
                'silinecekler' => $setToDelete, 
                'aciklama'     => $reason,
            ])
        );
        if (preg_match('/(\d+)/', $response->get('data'), $affectedRow)) {
            $this->setRowCount((int)$affectedRow[1]); 
            return true;
        }
        return false;
    }

    /**
     * getDocument
     */
    public function getDocument(string $uuid): array
    {
        $uuid = (string) $this->setUuid($uuid);
        $requestPaths = match ($this->documentType) {
            // GİB'in fatura düzenleme ekranı RG_BASITFATURA kullanıyor. Eski
            // istemcilerdeki RG_TASLAKLAR yolunu yalnızca salt-okunur uyumluluk
            // geri dönüşü olarak koruyoruz.
            DocumentType::Invoice             => [
                ['EARSIV_PORTAL_FATURA_GETIR', 'RG_BASITFATURA'],
                ['EARSIV_PORTAL_FATURA_GETIR', 'RG_TASLAKLAR'],
            ],
            DocumentType::ProducerReceipt     => [
                ['EARSIV_PORTAL_MUSTAHSIL_GETIR', 'RG_MUSTAHSIL'],
            ],
            DocumentType::SelfEmployedReceipt => [
                ['EARSIV_PORTAL_SERBEST_MESLEK_GETIR', 'RG_SERBEST'],
            ],
        };

        $firstFailure = null;
        foreach ($requestPaths as $index => $requestPath) {
            try {
                $document = $this->fetchDocument($requestPath, $uuid);
                if ($document === []) {
                    throw new ApiException('GİB belge detayı boş döndü.');
                }
                if (!isset($document['ettn'])) {
                    $document['ettn'] = $uuid;
                }
                return $document;
            } catch (ApiException $e) {
                $firstFailure ??= $e;
                if ($index < count($requestPaths) - 1) {
                    continue;
                }
                throw $this->normalizeDocumentDetailFailure($firstFailure);
            }
        }

        throw new ApiException('GİB belge detayı alınamadı.');
    }

    /**
     * Keep provider detail local to this read-only endpoint. Never expose the
     * raw provider text: it may echo request/session values. A numeric GİB
     * error code is the only value allowed into the user-facing message.
     */
    private function normalizeDocumentDetailFailure(ApiException $failure): ApiException
    {
        $response = $failure->getResponse();
        $providerError = is_array($response) ? ($response['data']['hata'] ?? null) : null;
        if (!is_scalar($providerError) || is_bool($providerError)) {
            return $failure;
        }

        $message = 'İstek başarısız oldu. GİB belge düzenleme detayını döndürmedi.';
        if (preg_match('/\bhata\s+kodu\s*:?\s*(\d{1,6}-\d{1,6})\b/iu', (string) $providerError, $matches) === 1) {
            $message .= ' Hata kodu: ' . $matches[1] . '.';
        }

        return new ApiException(
            $message,
            $failure->getRequest(),
            $failure->getResponse(),
            (int) $failure->getCode(),
            $failure
        );
    }

    /**
     * Execute one read-only document-detail route. Kept separate so the
     * compatibility order can be covered without issuing external requests.
     */
    protected function fetchDocument(array $requestPath, string $uuid): array
    {
        $response = new Client($this->getGateway('dispatch'),
            $this->setParams($requestPath, [
                'ettn' => $uuid,
            ])
        );
        $document = $response->get('data');
        if (!is_array($document) || $document === []) {
            throw new ApiException(
                'GİB belge detayı beklenen veri biçiminde dönmedi.',
                null,
                $response->get()
            );
        }
        return $document;
    }

    /**
     * getLastDocument
     */
    public function getLastDocument(): array
    {
        $lastDocument = $this->onlyCurrent()
                             ->setLimit(1)
                             ->sortDesc()
                             ->getAll(curdate('d/m/Y', '-1 year'), curdate('d/m/Y'));
                             
        return $lastDocument 
            ? $this->getDocument($lastDocument[0]['ettn']) 
            : [];
    }

    /**
     * getHtml
     */
    public function getHtml(string $uuid, bool $signed = true): mixed
    {
        $response = new Client($this->getGateway('dispatch'), 
            $this->setParams(['EARSIV_PORTAL_FATURA_GOSTER', 'RG_TASLAKLAR'], [
                'ettn'       => $this->setUuid($uuid), 
                'onayDurumu' => ($signed ? 'Onaylandı' : 'Onaylanmadı'),
            ])
        );
        $html = $response->get('data');
        if (!is_string($html) || trim($html) === '') {
            throw new ApiException(
                'GİB HTML görünümünü döndürmedi.',
                null,
                $response->get()
            );
        }
        return $html;
    }
    
    /**
     * getDownloadURL
     */
    public function getDownloadURL(string $uuid, bool $signed = true): string
    {
        return $this->getGateway('download') . '?' . http_build_query([
            'token'      => $this->token,
            'ettn'       => $this->setUuid($uuid),
            'onayDurumu' => ($signed ? 'Onaylandı' : 'Onaylanmadı'),
            'belgeTip'   => $this->documentType->value,
            'cmd'        => 'EARSIV_PORTAL_BELGE_INDIR'
        ]);
    }

    /**
     * saveToDisk
     *
     * @param  string         $uuid
     * @param  string|null    $dirName
     * @param  string|null    $fileName
     * @return string|boolean
     */
    public function saveToDisk(string $uuid, ?string $dirName = null, ?string $fileName = null): string|bool
    {
        $saveDir = realpath($dirName ?? '.' . DIRECTORY_SEPARATOR);
        $options = [
            'http' => [
                'user_agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/112.0.0.0 Safari/537.36'
            ]
        ];

        if (!$saveDir) {
            throw new InvalidArgumentException("Geçersiz dosya yolu: {$dirName}");
        }

        $baseName = trim((string) ($fileName ?? $uuid));
        if ($baseName === '' || preg_match('/[\/\\\\]/', $baseName) || preg_match('/[[:cntrl:]<>:"|?*]/', $baseName)) {
            throw new InvalidArgumentException('Geçersiz dosya adı. Dosya adı klasör yolu veya özel sistem karakterleri içeremez.');
        }

        $fullDir = rtrim($saveDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $baseName . '.zip';
        $contents = file_get_contents($this->getDownloadURL($uuid), false, stream_context_create($options));
        if ($contents !== false && file_put_contents($fullDir, $contents) !== false) {
            return $fullDir;
        }
        return false;
    }

    /**
     * cancellationRequest
     */
    public function cancellationRequest(string $uuid, string $explanation): string
    {
        $response = new Client($this->getGateway('dispatch'), 
            $this->setParams(['EARSIV_PORTAL_IPTAL_TALEBI_OLUSTUR', 'RG_TASLAKLAR'], [
                'ettn'          => $this->setUuid($uuid), 
                'onayDurumu'    => 'Onaylandı',
                'belgeTuru'     => $this->documentType->value,
                'talepAciklama' => $explanation,
            ])
        );
        return $response->get('data');
    }

    /**
     * objectionRequest
     */
    public function objectionRequest(string $uuid, ObjectionMethod $objectionMethod, string $documentId, string $documentDate, string $explanation): string
    {
        $response = new Client($this->getGateway('dispatch'), 
            $this->setParams(['EARSIV_PORTAL_ITIRAZ_TALEBI_OLUSTUR', 'RG_TASLAKLAR'], [
                'ettn'                => $this->setUuid($uuid), 
                'onayDurumu'          => 'Onaylandı',
                'belgeTuru'           => $this->documentType->value,
                'itirazYontemi'       => $objectionMethod->value,
                'referansBelgeId'     => $documentId,
                'referansBelgeTarihi' => $documentDate,
                'talepAciklama'       => $explanation,
            ])
        );
        return $response->get('data');
    }

    /**
     * getRequests
     */
    public function getRequests(string $startDate, string $endDate): array
    {
        if (!FormatValidator::date($startDate) || !FormatValidator::date($endDate)) {
            throw new InvalidFormatException('Tarih geçerli formatta değil.');
        }
        $response = new Client($this->getGateway('dispatch'), 
            $this->setParams(['EARSIV_PORTAL_GELEN_IPTAL_ITIRAZ_TALEPLERINI_GETIR', 'RG_IPTALITIRAZTASLAKLAR'], [
                'baslangic' => $startDate, 
                'bitis'     => $endDate,
            ])
        );
        return $response->get('data');
    }

    /**
     * getAll
     */
    public function getAll(string $startDate, string $endDate): array
    {
        if (!FormatValidator::date($startDate) || !FormatValidator::date($endDate)) {
            throw new InvalidFormatException('Tarih geçerli formatta değil.');
        }
        return $this->filterDocuments($this->listDocumentSummaries($startDate, $endDate));
    }

    /**
     * getAllIssuedToMe
     */
    public function getAllIssuedToMe(string $startDate, string $endDate, string $hourlySearch = 'NONE'): array
    {
        if (!FormatValidator::date($startDate) || !FormatValidator::date($endDate)) {
            throw new InvalidFormatException('Tarih geçerli formatta değil.');
        }
        $response = new Client($this->getGateway('dispatch'), 
            $this->setParams(['EARSIV_PORTAL_ADIMA_KESILEN_BELGELERI_GETIR', 'RG_ALICI_TASLAKLAR'], [
                'baslangic'            => $startDate, 
                'bitis'                => $endDate,
                'hourlySearchInterval' => $hourlySearch,
            ])
        );
        return $this->filterDocuments($response->get('data'));
    }

    /**
     * filterDocuments
     */
    protected function filterDocuments(?array $documents): array
    {
        if (is_null($documents)) return [];
        
        if (sizeof($this->filters)) {
            array_map(function ($key, $val) use (&$documents){
                $documents = array_filter($documents, function ($document) use ($key, $val) {
                    return isset($document[$key]) && (
                        $document[$key] === $val || str_contains(strtolower($document[$key]), strtolower($val))
                    );
                });
            }, array_keys($this->filters), $this->filters);
        }
        
        $this->setRowCount(sizeof($documents));
        $this->setFilters();

        if ($this->sortByDesc) {
            $documents = array_reverse($documents);
        }
        if (sizeof($this->limit)) {
            $documents = array_slice($documents, ...$this->limit); $this->setLimit();
        }
        return $this->mapColumn($documents);
    }

    /**
     * selectColumn
     */
    public function selectColumn(string $column, $key = null): self
    {
        $this->column = [$column, $key];
        return $this;
    }

    /**
     * mapColumn
     */
    public function mapColumn(array $data): array
    {
        if (sizeof($this->column)) {
            $data = array_column($data, ...$this->column);
            $this->column = [];
        }
        return $data;
    }

    /**
     * setFilters
     */
    protected function setFilters(array $filter = []): void
    {
        $this->filters = $filter ? array_merge($this->filters, $filter) : $filter;
    }

    /**
     * setLimit
     */
    public function setLimit(int $limit = 0, int $offset = 0): self
    {
        $this->limit = !$limit ? [] : [$offset, $limit];
        return $this;
    }

    /**
     * sortAsc
     */
    public function sortAsc(): self
    {
        $this->sortByDesc = false;
        return $this;
    }

    /**
     * sortDesc
     */
    public function sortDesc(): self
    {
        $this->sortByDesc = true;
        return $this;
    }

    /**
     * setRowCount
     */
    protected function setRowCount(int $rowCount = 0): void
    {
        $this->rowCount = $rowCount;
    }

    /**
     * rowCount
     */
    public function rowCount(): int
    {
        return $this->rowCount;
    }

    /**
     * setLastId
     */
    protected function setLastId(string $uuid): void
    {
        $this->lastId = $uuid;
    }

    /**
     * lastId
     */
    public function lastId(): string
    {
        return $this->lastId;
    }

    /**
     * onlySigned
     */
    public function onlySigned(): self
    {
        $this->setFilters(['onayDurumu' => 'Onaylandı']); 
        return $this;
    }

    /**
     * onlyUnSigned
     */
    public function onlyUnsigned(): self
    {
        $this->setFilters(['onayDurumu' => 'Onaylanmadı']); 
        return $this;
    }

    /**
     * onlyDeleted
     */
    public function onlyDeleted(): self
    {
        $this->setFilters(['onayDurumu' => 'Silinmiş']); 
        return $this;
    }

    /**
     * onlyCurrent
     */
    public function onlyCurrent(): self
    {
        $this->setFilters(['belgeTuru' => $this->documentType->value]); 
        return $this;
    }

    /**
     * onlyInvoice
     */
    public function onlyInvoice(): self
    {
        $this->setFilters(['belgeTuru' => DocumentType::Invoice->value]); 
        return $this;
    }

    /**
     * onlyProducerReceipt
     */
    public function onlyProducerReceipt(): self
    {
        $this->setFilters(['belgeTuru' => DocumentType::ProducerReceipt->value]);
        return $this;
    }

    /**
     * onlySelfEmployedReceipt
     */
    public function onlySelfEmployedReceipt(): self
    {
        $this->setFilters(['belgeTuru' => DocumentType::SelfEmployedReceipt->value]);
        return $this;
    }

    /**
     * findRecipientName
     */
    public function findRecipientName(string $value): self
    {
        $this->setFilters(['aliciUnvanAdSoyad' => $value]);
        return $this;
    }

    /**
     * findRecipientId
     */
    public function findRecipientId(string $value): self
    {
        $this->setFilters(['aliciVknTckn' => $value]);
        return $this;
    }

    /**
     * findDocumentId
     */
    public function findDocumentId(string $value): self
    {
        $this->setFilters(['belgeNumarasi' => $value]);
        return $this;
    }

    /**
     * findEttn
     */
    public function findEttn(string $value): self
    {
        $this->setFilters(['ettn' => $value]);
        return $this;
    }

    /**
     * setParams
     */
    public function setParams(array $command, array $payload = []): array
    {
        list($cmd, $pageName) = $command;

        return [
            'callid'   => Uuid::uuid1()->toString(),
            'token'    => $this->token,
            'cmd'      => $cmd,
            'pageName' => $pageName,
            'jp'       => json_encode($payload ?: (object) $payload),
        ];
    }

    /**
     * getPortalBaseUrl
     */
    protected function getPortalBaseUrl(): string
    {
        return $this->testMode
            ? self::API['gateways']['test']
            : self::API['gateways']['prod'];
    }

    /**
     * bootPortalSession
     *
     * GİB portalı login sonrası index.jsp üzerinden oturum cookie'lerini set ediyor.
     * Bu çağrı yapılmazsa dispatch istekleri "yarı kabul" durumunda kalıyor:
     * createDraft sessizce client UUID'sini görmezden geliyor, SMS imzalama
     * "İmzalama yapılırken bir hata meydana geldi" hatası dönüyor.
     */
    protected function bootPortalSession(): void
    {
        $portalVersion = (string) round(microtime(true) * 1000);
        $portalBaseUrl = $this->getPortalBaseUrl();

        new Client($portalBaseUrl . '/index.jsp', [
            'token' => $this->token,
            'v'     => $portalVersion,
        ], false, [
            'expect_json' => false,
            'headers' => [
                'referer' => $portalBaseUrl . '/intragiris.html',
            ],
        ]);

        Client::setReferer($portalBaseUrl . '/index.jsp?' . http_build_query([
            'token' => $this->token,
            'v'     => $portalVersion,
        ]));
    }

    /**
     * getGateway
     */
    public function getGateway(string $path): string
    {
        if(!array_key_exists($path, self::API['paths'])) {
            throw new InvalidArgumentException('Geçersiz path gönderildi.');
        }
        return ($this->testMode 
            ? self::API['gateways']['test']
            : self::API['gateways']['prod']) . self::API['paths'][$path];   
    }
}
