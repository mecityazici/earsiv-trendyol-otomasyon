# e-Arşiv Trendyol Bot

GİB e-Arşiv Portalı, Trendyol Satıcı API'si ve Telegram'ı tek panelde
birleştiren PHP/MySQL tabanlı fatura yönetim ve otomasyon uygulamasıdır.
Manuel işlemleri ve Telegram onaylı uçtan uca otomasyonu birlikte destekler.

**GİB e-Arşiv** · **Trendyol** · **Telegram** · **PHP 8.1+** · **MySQL/MariaDB**

> [!CAUTION]
> **PROD modunda SMS ile imzalama gerçek mali belge oluşturur.** İmzalanan belge
> taslak gibi değiştirilemez veya silinemez. Önce TEST ortamında doğrulama yapın;
> GİB/Trendyol kayıtları ile ürün ve KDV bilgilerini mali müşavirinizle kontrol
> edin.

> [!IMPORTANT]
> Proje tek satıcı ve tek GİB hesabı için tasarlanmıştır. Aynı veritabanını
> farklı Trendyol satıcıları veya GİB hesapları arasında paylaşmayın.

[Hızlı bakış](#hizli-bakis) · [Kapsam](#kapsam) ·
[Kurulum](#kurulum) · [Entegrasyonlar](#entegrasyonlar) ·
[İşletim ve güvenlik](#isletim) · [Geliştirme](#gelistirme)

<a id="hizli-bakis"></a>

## Hızlı bakış

| Alan | Yetenekler |
| --- | --- |
| Panel | Login sonrası otomasyon dashboard; Dikkat şeridi, sipariş/paket/UUID arama |
| GİB | Belge listeleme (tutar, sayfalama), detay/HTML/indir/sil satırdan, uygun taslak silme ve toplu SMS |
| Trendyol | Sipariş paketlerini çekme, 14 gün/Delivered/faturasız preset, paket bazlı taslak |
| Telegram | Toplu onay kartı (Hepsini Kes/Atla), çoklu Chat ID, SMS kodu, `/status` ve `/gunluk` |
| Otomasyon | Kesilebilir e-Arşiv → batch; kesilemeyenler `needs_review`; GİB taslağı → tek SMS → PDF → Trendyol |
| Güvenilirlik | Kalıcı çift-fatura bariyerleri, UUID korelasyonu, durum geçmişi ve dashboard |

```mermaid
flowchart LR
    TY["Trendyol siparişi"] --> CHECK["Mali uygunluk"]
    CHECK --> BATCH["Batch / Telegram onayı"]
    BATCH --> GIB["GİB e-Arşiv taslağı"]
    GIB --> SMS["Tek SMS ile imza"]
    SMS --> PDF["PDF doğrulama"]
    PDF --> UPLOAD["Trendyol'a yükleme"]
```

<details>
<summary><strong>Otomasyon akışının dokuz adımı</strong></summary>

1. Sipariş worker'ı seçilen Trendyol durumlarını ve son 1-14 günü tarar.
2. Daha önce faturalanmış veya yerel kanıtı bulunan paketler elenir. Bireysel
   e-Fatura, belirsiz belge tipi, eksik VKN/TCKN, yurt dışı veya TRY olmayan
   siparişler Telegram batch'ine girmez; `needs_review` kuyruğuna net nedenle
   yazılır. İşletme tercihi gereği kurumsal Trendyol siparişleri e-Fatura
   işaretinden bağımsız olarak e-Arşiv'e yönlendirilir.
3. Yalnız kesilebilir e-Arşiv siparişleri tek batch içinde toplanır.
4. Batch Telegram'dan onaylanır. Dashboard'dan onay öncesi tek sipariş
   çıkarılabilir (`rejected`); kalanlar Hepsini Kes ile kesilir. Otomatik onay
   açıksa yalnız pozitif tutarlı ve limitten **kesin olarak düşük** kesilebilir
   siparişlerin tamamı otomatik onaylanabilir.
5. Her paket için kalıcı claim alınır ve GİB e-Arşiv taslağı oluşturulur.
6. Batch için tek GİB SMS doğrulaması başlatılır.
7. Altı karakterli alfanümerik SMS kodu Telegram'a veya panele girilir.
8. Belgeler imzalanır, indirilir, PDF olarak doğrulanır ve Trendyol'a yüklenir.
9. Sonuç ve tüm durum geçişleri veritabanına kaydedilir.

</details>

<a id="kapsam"></a>

## Kapsam ve kritik sınırlar

Panelin otomatik faturalandırma kanalı yalnızca **e-Arşiv**'dir.

| Koşul | Sistem davranışı | Operatörün yapacağı |
| --- | --- | --- |
| Kurumsal sipariş (`commercial=true`) | `eInvoiceAvailable` değerinden bağımsız e-Arşiv taslağı oluşturur | İşletme tercihinin mali uygunluğunu izleyin |
| Bireysel siparişte `eInvoiceAvailable=true` | e-Arşiv taslağı oluşturmaz | e-Fatura sürecini ayrı yürütün |
| Bireysel siparişte e-Fatura sinyali geçersiz | Fail-closed durur | Belge türünü manuel doğrulayın |
| Fatura veya teslimat ülkesi TR değil | Siparişi eler | e-İhracat/yurt dışı sürecini kullanın |
| Para birimi TRY değil | Siparişi eler | Uygun mali süreci manuel belirleyin |
| Trendyol, yerel onay ve GİB modeli farkı 0,02 TL'den büyük | Taslak oluşturmaz | Kaynak tutarları uzlaştırın |
| VKN/TCKN, ürün, miktar veya tutar eksik/geçersiz | Taslak oluşturmaz | Sipariş verisini düzeltin |
| Trendyol satırında KDV oranı yok | Mevcut kod %18 kullanır | Canlı öncesi vergi oranını doğrulayın |

Bu uygulama sertifikalı ve versiyonlanmış genel bir e-Fatura API'si değildir;
GİB e-Arşiv Portalı'nın web servis komutlarına bağlıdır. GİB veya Trendyol
sözleşme/yanıt değişiklikleri entegrasyon güncellemesi gerektirebilir.

<a id="kurulum"></a>

## Kurulum

### Gereksinimler

| Bileşen | Gereksinim |
| --- | --- |
| PHP | Uygulama için 8.1+, geliştirme ve PHPUnit 11 için 8.2+ |
| PHP eklentileri | `pdo_mysql`, `openssl`, `mbstring`, `dom`, `gd`, `iconv`, `json`, `zlib`, `fileinfo` |
| Veritabanı | MySQL veya MariaDB, InnoDB ve `utf8mb4` |
| Bağımlılıklar | Composer 2 |
| Web sunucusu | Apache, Nginx veya IIS; üretimde HTTPS |
| Worker | CLI PHP çalıştırabilen cron/görev zamanlayıcı |
| Ağ | GİB, Trendyol ve Telegram uçlarına dış HTTPS erişimi |

<details>
<summary><strong>PHP eklentileri ve yazılabilir dizinler</strong></summary>

Gerekli eklentiler:

- `pdo_mysql`
- `openssl` ve AES-256-GCM desteği
- `mbstring`, `dom`, `gd`, `iconv`
- `json`, `zlib`, `fileinfo`

GİB arşivlerini açmak için `ext-zip` kuvvetle önerilir. Windows'ta PowerShell
yedek yolu bulunsa da Linux üretim ortamında `ext-zip` kurun.

`downloads/` ve `app/storage/` PHP/cron kullanıcısı tarafından yazılabilir
olmalıdır. Manuel PDF yükleme kullanılacaksa `upload_max_filesize` ve
`post_max_size` değerleri 10 MB sınırını karşılamalıdır.

</details>

### 1. Projeyi kurun

```bash
git clone https://github.com/mecityazici/earsiv-trendyol-otomasyon.git fatura-entegre
cd fatura-entegre
composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction
```

Geliştirme ortamında test araçlarını da kurmak için `composer install`
kullanın.

### 2. Boş veritabanını hazırlayın

```sql
CREATE DATABASE fatura_entegre
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

CREATE USER 'fatura_app'@'localhost' IDENTIFIED BY 'GUCLU_BIR_PAROLA';

GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX
  ON fatura_entegre.*
  TO 'fatura_app'@'localhost';
```

Paylaşımlı hosting kullanıyorsanız aynı işlemleri hosting panelinden yapın.
Tablolar ilk bağlantıda gerektiğinde otomatik oluşturulur ve güncellenir.
Bilinmeyen/eski SQL dump'ı içe aktarmayın; boş `utf8mb4` DB ile başlayın.
Uygulama ve şema yükseltmeleri için CRUD izinlerinin yanında `CREATE`,
`ALTER` ve `INDEX` zorunludur.

### 3. Yerel yapılandırmayı oluşturun

| Ortam | Komut |
| --- | --- |
| Linux/macOS | `cp app/config.local.php.example app/config.local.php` |
| PowerShell | `Copy-Item app/config.local.php.example app/config.local.php` |

Kalıcı uygulama anahtarını üretin:

```bash
php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
```

<details>
<summary><strong>app/config.local.php örneği</strong></summary>

```php
<?php

return [
    // Bu kısa yer tutucuyu yukarıdaki komutun çıktısıyla değiştirin.
    'app_secret' => 'DEGISTIR',

    'db' => [
        'host' => 'localhost',
        'port' => 3306,
        'database' => 'fatura_entegre',
        'username' => 'fatura_app',
        'password' => 'GUCLU_BIR_PAROLA',
    ],

    // İsteğe bağlı GitHub webhook deploy anahtarı.
    // 'deploy_secret' => 'AYRI_BIR_RASTGELE_ANAHTAR',

    // İsteğe bağlı, yalnız güvenilir HTTPS PDF servisi için.
    // 'pdf_service' => [
    //     'url' => 'https://pdf-servisi.example/render',
    //     'token' => 'SERVIS_ERISIM_ANAHTARI',
    // ],

    'debug' => false,
];
```

</details>

`app_secret` yerine `FATURA_APP_SECRET` ortam değişkeni kullanılabilir. Web
sunucusu ile iki cron worker'ı aynı sabit anahtarı görmelidir.

> [!WARNING]
> Anahtar kaybolursa şifrelenmiş GİB parolası, Trendyol API secret'ı ve Telegram
> bot token'ı çözülemez. Anahtarı yedekleyin ve çalışan sistemde kontrolsüz
> değiştirmeyin. Otomatik anahtar rotasyonu yoktur.

Unix sunucularda dosyayı yalnız uygulama kullanıcısına açın:

```bash
chmod 600 app/config.local.php
```

### 4. Web sunucusunu bağlayın

Giriş noktası proje kökündeki `index.php` dosyasıdır.

| Sunucu | Yapılandırma |
| --- | --- |
| Apache | Kökteki `.htaccess`; `mod_rewrite` açık, `AllowOverride All` |
| Nginx | `config/nginx-security.conf.example` içeriğini ilgili `server {}` bloğuna dahil edin |
| IIS | Kökteki `web.config` |
| Reverse proxy | `X-Forwarded-Proto: https` başlığını doğru iletin |

Kurallar `app/`, `cron/`, `src/`, `vendor/`, `downloads/`, log, dump ve
yapılandırma dosyalarına doğrudan web erişimini kapatmalıdır. `robots.txt` bir
güvenlik önlemi değildir; üretimde HTTPS kullanın.

<details>
<summary><strong>Sunucuya özel güvenlik notları</strong></summary>

Apache PHP-FPM/FastCGI kullanırken `.htaccess` içindeki `php_flag` satırı HTTP
500 üretiyorsa `display_errors=Off` ayarını `php.ini` veya pool
yapılandırmasına taşıyın.

Henüz yönetici yokken ilk kurulum ekranı erişilebilirdir. İlk internet
erişiminden önce siteyi bakım modu, IP allowlist veya VPN arkasında tutun.

</details>

### 5. İlk açılışı tamamlayın

1. Paneli açın ve 3-64 karakterlik kullanıcı adı ile en az sekiz karakterlik
   parola oluşturun.
2. **Ayarlar → GİB Ayarları** bölümünü doldurun.
3. **Ayarlar → Trendyol Ayarları** bölümünde ortam, Seller ID, API Key,
   API Secret ve User-Agent değerlerini kaydedin.
4. Önce TEST modunda manuel taslak, listeleme ve indirme akışlarını doğrulayın.
5. Telegram otomasyonunu en son yapılandırıp etkinleştirin.

DB bağlantısı veya auth şeması doğrulanamazsa panel ayrıntı sızdırmadan `503`
döndürür.

<a id="entegrasyonlar"></a>

## Entegrasyonları yapılandırma

### GİB ve Trendyol

| Servis | Ayar | Operasyon notu |
| --- | --- | --- |
| GİB TEST | Portalın önerdiği test kullanıcısı | Hesap web oturumunda sabitlenmeye çalışılır; test hesabı/taslak sürekliliği garanti değildir |
| GİB PROD | Gerçek kullanıcı kodu ve parola | SMS imzası gerçek mali belge oluşturur |
| Trendyol PROD | `https://apigw.trendyol.com` | Seller ID, API Key, API Secret ve tanımlayıcı User-Agent gerekir |
| Trendyol STAGE | `https://stageapigw.trendyol.com` | IP allowlist veya ek erişim yetkisi gerekebilir |

Kendi entegrasyonunuzda User-Agent için `SellerId - SelfIntegration` biçimini kullanın.
Trendyol'a gönderilen dosya gerçek PDF olmalı ve 10 MB'ı aşmamalıdır.

Sipariş paketi okumaları satıcı ve ortam bazında ortak MySQL limiter'dan geçer. Klasik
endpoint çağrıları en az 2,1 saniye, cursor stream çağrıları en az 5 saniye
aralıklıdır. `429` yanıtında `Retry-After` uygulanır; başlık yoksa sınırlı geri çekilme
kullanılır. Bu koordinasyon için `trendyol_api_rate_limits` tablosu ilk bağlantıda
otomatik oluşturulur.
Sipariş Tarihi filtreleri klasik endpoint'i; Paket Güncelleme filtreleri ve periyodik
otomasyon taraması `orders/stream` cursor akışını kullanır.
`app_secret` tanımlıysa GİB parolası ile Trendyol/Telegram secret alanları
AES-256-GCM kullanılarak MySQL'de şifrelenir.

### Telegram

Bot webhook yerine `getUpdates` polling kullanır; aynı botta Telegram webhook'u
tanımlıysa polling çalışmayabilir.

1. BotFather üzerinden bot oluşturun ve özel sohbetten `/start` gönderin.
2. Panelde **Otomasyon Ayarları** sayfasına bot token'ını ve yetkili Chat ID'leri
   kaydedin.
3. Birden fazla Chat ID'yi virgülle ayırın. Bildirim tüm yetkili sohbetlere
   gider; herhangi biri onay veya SMS kodu verebilir.
4. Test mesajını gönderin; sipariş durumlarını, çalışma saatlerini ve 1-14 günlük
   tarama aralığını belirleyin.
5. İlk canlı denemelerde otomatik onay limitini `0` bırakarak kapalı tutun.

GİB SMS kodu altı karakterli ve alfanümerik olabilir. Grup kullanıyorsanız
BotFather'dan **Group Privacy** ayarını kapatıp botu yeniden ekleyin veya kodu
bot mesajına yanıt olarak gönderin. `/status` bekleyen onay, inceleme kuyruğu ve
SMS bekleyen batch sayılarını gösterir. `/gunluk` aynı günün dönem özetini ekler
(`/status`'u bozmaz).

Login sonrası varsayılan sayfa **Otomasyon** dashboard'dur. Üstteki Dikkat
şeridi belirsiz taslak, failed, SMS bekleyen ve `needs_review` sayılarına
götürür. Tehlikeli silme işlemleri **Ayarlar → Bakım** altındadır (onay metni
`SIL`). Tespit edilen Chat ID için **Ekle ve kaydet** kullanılabilir.

### Cron görevleri

```cron
0 * * * * cd /var/www/fatura-entegre && /usr/bin/php cron/automation_poll_orders.php >> app/storage/cron-orders.log 2>&1
* * * * * cd /var/www/fatura-entegre && /usr/bin/php cron/automation_poll_telegram.php >> app/storage/cron-telegram.log 2>&1
```

| Worker | Sıklık | Davranış |
| --- | --- | --- |
| Sipariş | Saat başı | Yalnız seçilen İstanbul saatlerinde çalışır; varsayılan `9,14,18` |
| Telegram | Her dakika | Butonları ve süresi kısa SMS kodlarını işler |
| Ortak | MySQL kilidi | Üst üste binen turlardan biri güvenle sonraki çalışmaya kalır |

Sipariş cron'unu her dakika çalıştırmak, seçili saatin her dakikasında Trendyol
taraması üretir; saatlik tanım önerilir.

<details>
<summary><strong>Manuel tetikleme ve --force uyarısı</strong></summary>

```bash
php cron/automation_poll_orders.php --force
php cron/automation_poll_telegram.php
```

`--force` yalnız saat filtresini atlar; gerçek API çağrısı ve bildirim üretir.
Ayarlar doğrulanmadan PROD ortamında kullanmayın.

</details>

<a id="isletim"></a>

## İşletim ve güvenlik

### Çift fatura koruması

| Mekanizma | Koruduğu durum |
| --- | --- |
| Paket claim'i | Trendyol paketini `shipmentPackageId` bazında tek işlemle sınırlar |
| Manuel claim | Tek kullanımlık token'ı içerik özeti ve etkin GİB hesabına bağlar |
| UUID korelasyonu | Yanıt UUID'sini ön listede yokluk ve iki kararlı son liste okumasıyla; belgeyi tarih, alıcı, tutar ve varsa sipariş numarasıyla doğrular |
| Kalıcı kanıt | Başarılı paket/UUID eşleşmesini dashboard temizliği ve arşivlemede korur |
| Belirsiz durum | Yanıt kaybı/çökme/eşleştirme hatasında `uncertain` veya `creation_unknown` oluşturur |

> [!WARNING]
> `uncertain` veya `creation_unknown` kaydını körlemesine yeniden denemeyin;
> claim/kuyruk tablolarını elle silmeyin. Taslak uzak sistemde oluşmuş olabilir.
> Önce GİB Portalı'nı ve Trendyol fatura durumunu kontrol edin.

Belirsiz taslak portalda bulunur ve silinmesi gerekirse **Belge Sil** ekranının
istediği doğrulama eşlemesini kullanın. Yerel mali kanıt yalnız GİB silmesi tam
doğrulandıktan ve aktif otomasyon olmadığı görüldükten sonra temizlenir.

Taslak silinmeyecekse **Trendyol Paketleri > Belirsiz GİB taslağını pakete bağla**
akışı kullanılır. UUID zorunlu değildir: tekil taslak tarih/VKN/tutar/sipariş no
ile bulunabiliyorsa boş bırakılır. Bu işlem yeni fatura oluşturmaz; eşleşen
taslağı GİB'den salt okunur doğrular. Tarih, alıcı VKN/TCKN ve tutar tam eşleşir;
GİB düzenleme detayı kullanılamıyorsa aynı alanlar salt okunur HTML görünümündeki
QR verisinden doğrulanır. Sipariş numarası varsa o da birebir eşleşir; GİB bu alanı
döndürmüyorsa yalnız operatörün açıkça onayladığı tek UUID kullanılır. Ardından
`uncertain` claim ile kuyruk tek transaction'da tamamlanır.

Trendyol PDF yüklemesi timeout verirse önce `invoiceLink`/fatura durumunu
kontrol edin; dosyayı hemen yeniden göndermeyin.

### Uygulama güvenliği

| Yerleşik koruma | Operatör sorumluluğu |
| --- | --- |
| Tek tenant admin, bcrypt cost 12 | Güçlü ve benzersiz yönetici parolası |
| Beş hatada 15 dakika kilit | İnternete açık kurulumda VPN/IP allowlist/WAF |
| Login/logout'ta session ID yenileme | HTTPS ve doğru reverse proxy başlıkları |
| Panel POST'larında CSRF | Web sunucusu erişim kurallarını gerçekten etkinleştirme |
| `HttpOnly`, `SameSite=Lax`, HTTPS'te `Secure` cookie | Sabit `app_secret` değerini web ve cronlarda ortak kullanma |
| `no-store` ve temel güvenlik başlıkları | DB/config için şifreli ve düzenli yedek |
| DB/auth hatasında fail-closed `503` | Hassas dosyalara ve runtime dizinlerine sınırlı erişim |

Yerleşik rol sistemi, uygulama MFA'sı ve boşta oturum zaman aşımı yoktur.

Salt okunur güvenlik kontrolü:

```bash
php bin/security-doctor.php
php bin/security-doctor.php --strict
```

<details>
<summary><strong>Uygulama anahtarı ve mevcut sırlar</strong></summary>

`app_secret` tanımlı değilse geriye uyumluluk nedeniyle servis sırları düz
metin saklanabilir. Anahtarı sonradan eklemek mevcut kayıtları topluca
şifrelemez; GİB, Trendyol ve otomasyon ayarlarını panelden yeniden kaydedin.

Üretimde `debug=false`, en az 32 baytlık sabit secret ve güvenli anahtar yedeği
kullanın. Anahtarı değiştirmeden önce yedek alın; otomatik rotation yoktur.

</details>

<details>
<summary><strong>PDF üretimi ve çalışma zamanı verileri</strong></summary>

İmzalı belgeler `downloads/gib_pdfs/` altında işlenir. Dönüştürme sırası:

1. Yapılandırılmış harici PDF servisi
2. `wkhtmltopdf`
3. Headless Chrome/Chromium/Edge
4. mPDF
5. DomPDF

Harici `pdf_service` kullanılırsa müşteri ve mali veri içeren GİB HTML'i
servise gönderilir. Yalnız size ait, denetlenen HTTPS servis kullanın.

PDF, HTML, ZIP ve hata logları müşteri/mali veri içerebilir. `downloads/` ile
`app/storage/` için erişim, saklama, yedekleme ve silme politikası belirleyin;
bu dosyaları Git'e eklemeyin.

</details>

### Güncelleme ve dağıtım

1. Sipariş ve Telegram cron'larını durdurun.
2. DB ile `app/config.local.php` dosyasını yedekleyin.
3. Değişiklikleri test/CI ortamında doğrulayın.
4. Kodu ve Composer bağımlılıklarını güncelleyin.
5. Güvenlik doktorunu çalıştırın; gerekirse PHP-FPM/OPcache'i yenileyin.
6. Login, dashboard ve şema smoke testini tamamlayıp cron'ları açın.

```bash
git pull --ff-only origin main
composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction
php bin/security-doctor.php --strict
```

Şema ayrı migration komutu yerine ilk web/cron bağlantısında
`CREATE TABLE IF NOT EXISTS` ve kontrollü `ALTER` ile güncellenir. İlk istekte
DB kullanıcısının `CREATE`, `ALTER` ve `INDEX` yetkileri gerekir.

<details>
<summary><strong>GitHub webhook ve otomatik pull sınırları</strong></summary>

`deploy.php`, `deploy_secret` tanımlıysa GitHub
`X-Hub-Signature-256` imzasını doğrular. Standart GitHub push payload'ında
yalnız `main` ref'ini işleyip `git pull origin main` çalıştırır; secret yoksa
endpoint kapalıdır. Event/ref başlığı olmayan fakat aynı HMAC anahtarıyla geçerli
imzalanmış geriye uyumlu istekler de kabul edilebilir. Secret'ı yalnız webhook
göndericisiyle paylaşın.

Bu endpoint ve yalnız `git pull` yapan harici GitHub polling cron'u şunları
sağlamaz: Composer kurulumu, bakım kilidi, yedek, sağlık kontrolü, OPcache
yenileme ve rollback. Bu adımları ayrı deploy wrapper'ı yönetmelidir.
Ayrıntılar Git'e alınmayan `deploy.log` dosyasına yazılır.

</details>

### Sorun giderme

<details>
<summary><strong>Panel 503 dönüyor</strong></summary>

- DB host, port, ad, kullanıcı ve parolayı kontrol edin.
- `CREATE`, `ALTER` ve `INDEX` izinlerini doğrulayın.
- Ayrıntılar tarayıcıya yazılmadığı için PHP hata logunu inceleyin.

</details>

<details>
<summary><strong>Telegram mesajı veya SMS kodu işlenmiyor</strong></summary>

- Otomasyon, bot token'ı ve yetkili Chat ID listesini kontrol edin.
- Telegram cron'unun her dakika çalıştığını doğrulayın.
- Aynı botta webhook bulunmadığını kontrol edin.
- Grup kullanıyorsanız Group Privacy/bot yetkisini kontrol edin.
- `app/storage/` altındaki otomasyon ve cron loglarını inceleyin.

</details>

<details>
<summary><strong>Yeni Trendyol siparişi bulunmuyor</strong></summary>

- Sipariş durumu, 1-14 günlük aralık ve seçilen İstanbul saatini kontrol edin.
- Paketin daha önce faturalanmış, yurt dışı, TRY dışı veya bireysel e-Fatura
  kapsamındaki bir alıcıya ait olup olmadığını inceleyin.
- STAGE kullanıyorsanız IP erişim yetkisini doğrulayın.

</details>

<details>
<summary><strong>PDF üretilemiyor veya yüklenmiyor</strong></summary>

- `downloads/` yazma iznini ve boş disk alanını kontrol edin.
- `ext-zip`, `fileinfo`, mPDF ve DomPDF gereksinimlerini doğrulayın.
- Gerekirse headless Chromium veya `wkhtmltopdf` kurun.
- Dosyanın gerçek PDF ve 10 MB'dan küçük olduğunu kontrol edin.

</details>

<details>
<summary><strong>Güncelleme sunucuya yansımıyor</strong></summary>

- `git rev-parse HEAD` ile çalışan commit'i doğrulayın.
- Güncelleme cron'u veya `deploy.log` çıktısını inceleyin.
- `composer.lock` değiştiyse `composer install --no-dev` çalıştırın.
- OPcache timestamp kontrolü kapalıysa PHP-FPM/OPcache'i yenileyin.

</details>

<a id="gelistirme"></a>

## Geliştirme ve test

Temel doğrulama:

```bash
composer validate --strict
composer audit --locked
composer check-platform-reqs --no-dev
vendor/bin/phpunit
```

Windows PowerShell'de PHPUnit komutu `vendor\bin\phpunit` olarak da
çalıştırılabilir.

| Test türü | Komut | Yan etki / gereksinim |
| --- | --- | --- |
| Varsayılan | `vendor/bin/phpunit` | `integration` ve `external` hariç; gerçek GİB/Trendyol mutasyonu yapmaz |
| Entegrasyon | `vendor/bin/phpunit --group integration` | Yerel MySQL ve sahte servisler kullanır; ayrı test DB'leri oluşturup siler ve `CREATE DATABASE`/`DROP DATABASE` ister |
| Dış test | `vendor/bin/phpunit --group external` | Ortak GİB TEST portalında taslak oluşturabilir/değiştirebilir |

> [!CAUTION]
> `external` grubunu yalnız bilinçli çalıştırın; hiçbir zaman üretim kimlik
> bilgileriyle kullanmayın. Entegrasyon testlerine de üretim DB hesabı vermeyin.

<details>
<summary><strong>Proje dizinleri</strong></summary>

| Yol | Görev |
| --- | --- |
| `index.php` | Ön denetleyici, güvenlik başlıkları, auth ve action akışı |
| `app/bootstrap.php` | DB şeması, GİB/Trendyol/PDF yardımcıları |
| `app/actions.php` | Panel form ve işlem denetleyicileri |
| `app/auth.php` / `app/crypto.php` | Oturum, kilit, CSRF ve secret şifreleme |
| `app/manual_invoice.php` | Manuel fatura uygunluğu ve idempotency |
| `app/automation/` | Şema, bütünlük kontrolleri ve durum makinesi |
| `cron/` | Trendyol sipariş ve Telegram polling worker'ları |
| `src/` | Gömülü GİB istemcisi, modeller ve enum'lar |
| `pages/` / `views/` | Panel sayfaları ve ortak arayüz |
| `bin/security-doctor.php` | Salt okunur güvenlik teşhisi |
| `tests/` | Unit, regresyon, entegrasyon ve dış testler |
| `downloads/` / `app/storage/` | Git dışı belge, PDF ve loglar |
| `config/` | Web sunucusu güvenlik örnekleri |
| `deploy.php` | İsteğe bağlı, imzalı GitHub webhook alıcısı |

`src/` içindeki `Mlevent\Fatura` namespace'i gömülü istemcinin geriye
uyumluluğu için korunur. Bu repository bir Composer kütüphanesinden çok
doğrudan dağıtılan operasyon panelidir.

</details>

## Lisans ve sorumluluk

Proje [MIT Lisansı](LICENSE) ile yayımlanır. Gömülü GİB istemcisi
[mlevent/fatura](https://github.com/mlevent/fatura) projesinden türetilmiştir
ve aynı MIT lisansı altındadır.

Bu yazılım resmi bir GİB, Trendyol veya Telegram ürünü değildir ve mali/hukuki
danışmanlık sağlamaz. Dış servis çağrıları uzak sistemlerde yan etki
oluşturabilir. Canlı kullanım, mevzuata uygunluk, ürün/KDV bilgileri, belge
kontrolü, yedekleme ve operasyonel sonuçlar uygulamayı işleten kişinin
sorumluluğundadır.
