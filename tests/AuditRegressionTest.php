<?php

declare(strict_types=1);

use Mlevent\Fatura\Client;
use Mlevent\Fatura\Enums\DocumentType;
use Mlevent\Fatura\Gib;
use Mlevent\Fatura\Utils\FormatValidator;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../app/automation/telegram.php'; // automationLooksLikeSmsCode

/**
 * Tam sistem denetiminde bulunup düzeltilen sorunlar için regresyon koruması.
 * MySQL gerektirmez — varsayılan test paketinde çalışır.
 */
class AuditRegressionTest extends TestCase
{
    /**
     * GİB SMS onay kodu 6 karakter ALFANÜMERİK'tir (ör. "DMP2BG"). Telegram bot'un
     * kod tanıma kalıbı yanlışlıkla \d{6}'ya (yalnız rakam) daraltılınca gerçek
     * harfli kodlar sessizce reddediliyor, imzalama hiç ilerlemiyordu.
     */
    public function testSmsCodeMatcherAcceptsAlphanumericGibCodes(): void
    {
        // gerçek GİB kod örnekleri
        $this->assertTrue(automationLooksLikeSmsCode('DMP2BG'), 'harfli GİB kodu kabul');
        $this->assertTrue(automationLooksLikeSmsCode('123456'), 'salt rakam kod kabul');
        $this->assertTrue(automationLooksLikeSmsCode('A1B2C3'), 'karışık kod kabul');
        $this->assertTrue(automationLooksLikeSmsCode('  DMP2BG  '), 'boşluk trim edilir');
        // kod OLMAYANLAR reddedilmeli
        $this->assertFalse(automationLooksLikeSmsCode('evet'), '4 harf kod değil');
        $this->assertFalse(automationLooksLikeSmsCode('tamam'), '5 harf kod değil');
        $this->assertFalse(automationLooksLikeSmsCode('/gunluk'), 'gunluk komut kod değil');
        $this->assertFalse(automationLooksLikeSmsCode('/status'), 'komut kod değil');
        $this->assertFalse(automationLooksLikeSmsCode('DMP2BG7'), '7 karakter kod değil');
        $this->assertFalse(automationLooksLikeSmsCode('DMP 2B'), 'içinde boşluk kod değil');
    }

    /**
     * FormatValidator::date artık ^...$ ile sabitli; gömülü/sonrası çöp tarihler
     * doğrulamadan geçmemeli (aksi halde bozuk tarih GİB payload'una giderdi).
     */
    public function testDateValidatorIsAnchored(): void
    {
        $this->assertTrue(FormatValidator::date('15/06/2026'), 'geçerli tarih kabul');
        $this->assertTrue(FormatValidator::date('31/12/2026'), '31/12 geçerli');
        $this->assertTrue(FormatValidator::date('29/02/2024'), 'artık yıl tarihi kabul');
        $this->assertFalse(FormatValidator::date('01/13/2026'), '13. ay reddedilir');
        $this->assertFalse(FormatValidator::date('31/02/2026'), 'Şubat 31 reddedilir');
        $this->assertFalse(FormatValidator::date('29/02/2025'), 'artık olmayan yılda Şubat 29 reddedilir');
        $this->assertFalse(FormatValidator::date('31/04/2026'), '30 günlük ayda 31 reddedilir');
        $this->assertFalse(FormatValidator::date('15/06/2026abc'), 'sondaki çöp reddedilir');
        $this->assertFalse(FormatValidator::date('xx 15/06/2026 yy'), 'gömülü tarih reddedilir');
        $this->assertFalse(FormatValidator::date('99/99/9999 15/06/2026'), 'çoklu-embed reddedilir');
        $this->assertFalse(FormatValidator::date('00/06/2026'), '00 gün reddedilir');
        $this->assertFalse(FormatValidator::date('32/01/2026'), '32 gün reddedilir');
    }

    /**
     * Client::get() ve object() var olmayan anahtar/property'de warning/null-zorlaması
     * yerine güvenle null döner.
     */
    public function testClientGetAndObjectAreNullSafe(): void
    {
        $rc = new ReflectionClass(Client::class);
        $obj = $rc->newInstanceWithoutConstructor();
        $prop = $rc->getProperty('response');
        $prop->setAccessible(true);
        $prop->setValue($obj, ['result' => 'ok']); // 'data' anahtarı YOK

        $this->assertNull($obj->get('data'), 'get() var olmayan anahtarda null');
        $this->assertSame('ok', $obj->get('result'), 'get() var olan anahtar');
        $this->assertNull($obj->object('data'), 'object() var olmayan property null');
    }

    public function testTelegramStatusCountsWaitingSmsBatchesAndReviewQueue(): void
    {
        $text = telegramFormatOperatorStatus([
            'pending_approval' => 2,
            'needs_review' => 3,
            'creation_unknown' => 1,
        ], 4, [
            'from' => '2026-08-01',
            'to' => '2026-08-19',
            'signed_count' => 10,
            'signed_amount' => 1234.5,
            'uploaded_count' => 10,
            'unknown_open' => 1,
            'needs_review_open' => 3,
        ]);
        $this->assertStringContainsString('İnceleme', $text);
        $this->assertStringContainsString('SMS bekleyen batch: <b>4</b>', $text);
        $this->assertStringContainsString('İmzalanan: <b>10</b>', $text);
        $this->assertStringContainsString('Belirsiz açık: <b>1</b>', $text);
    }

    /**
     * getToken() login öncesi (token null) TypeError yerine boş string döner.
     */
    public function testGetTokenReturnsEmptyStringBeforeLogin(): void
    {
        $gib = new Gib(DocumentType::Invoice);
        $this->assertSame('', $gib->getToken());
    }
}
