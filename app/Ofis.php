<?php
declare(strict_types=1);

namespace Vexa;

use Vexa\Ai\Anthropic;
use Vexa\Ai\Http;
use Vexa\Ai\OpenAiCompat;
use Vexa\Ai\Providers;

defined('VEXA') || exit;

/**
 * "Ramazan'ın Sanal Ofisi" bağlantısı (Sanal Ofis Uyum Standardı v1).
 * - Uygulamanın gerçek işlevleri (ajanlar) yaptıklarını buraya kaydeder.
 * - durum.php bu kayıtları salt okunur olarak sunar.
 * - Anahtar ve önbellek public_html DIŞINDA, bu projeye özel adlı dosyalarda durur.
 */
final class Ofis
{
    private const CACHE_SECONDS = 45;
    private const BUSY_STALE = 300;
    private const KEEP_DAYS = 14;
    private const MAX_EVENTS = 2000;

    // ---------- Dosya yerleri (public_html dışı, projeye özel) ----------

    /** public_html'in bir üst klasörü. */
    public static function privateDir(): string
    {
        $doc = realpath((string)($_SERVER['DOCUMENT_ROOT'] ?? '')) ?: '';
        $root = realpath(VEXA_ROOT) ?: VEXA_ROOT;
        if ($doc !== '' && str_starts_with($root . '/', rtrim($doc, '/') . '/')) {
            return dirname($doc);
        }
        // Belge kökü bilinmiyorsa (komut satırı vb.) uygulama klasörünün bir üstü.
        return dirname($root);
    }

    /** Projenin klasör adı; uygulama doğrudan public_html'deyse "vexa_asistan". */
    public static function projectSlug(): string
    {
        $doc = realpath((string)($_SERVER['DOCUMENT_ROOT'] ?? '')) ?: '';
        $root = realpath(VEXA_ROOT) ?: VEXA_ROOT;
        $name = ($doc !== '' && rtrim($doc, '/') === rtrim($root, '/')) ? 'vexa_asistan' : basename($root);
        $slug = strtolower(preg_replace('/[^A-Za-z0-9_]+/', '_', $name) ?? '');
        $slug = trim($slug, '_');
        return $slug !== '' && !in_array($slug, ['public_html', 'private_html', 'www', 'htdocs', 'html'], true) ? $slug : 'vexa_asistan';
    }

    public static function keyFile(): string
    {
        return self::privateDir() . '/ofis_anahtar_' . self::projectSlug() . '.php';
    }

    public static function cacheFile(): string
    {
        return self::privateDir() . '/ofis_onbellek_' . self::projectSlug() . '.json';
    }

    // ---------- Anahtar ----------

    public static function hasKey(): bool
    {
        return self::readKey() !== '';
    }

    private static function readKey(): string
    {
        $f = self::keyFile();
        if (!is_file($f)) {
            return '';
        }
        $raw = (string)@file_get_contents($f);
        return preg_match("/'([A-Za-z0-9_\\-]{16,200})'/", $raw, $m) ? $m[1] : '';
    }

    public static function saveKey(string $key): void
    {
        $key = trim($key);
        if (!preg_match('/^[A-Za-z0-9_\-]{16,200}$/', $key)) {
            throw new UserError('Anahtar geçersiz görünüyor. Sanal Ofis\'teki anahtarı olduğu gibi yapıştır.');
        }
        $content = "<?php\n// Vexa Asistan: Sanal Ofis okuma anahtarı. Bu dosya yalnızca bu projeye aittir.\nreturn '" . $key . "';\n";
        $f = self::keyFile();
        if (@file_put_contents($f, $content, LOCK_EX) === false) {
            throw new UserError('Anahtar public_html dışına kaydedilemedi. Sunucu bu klasöre yazmaya izin vermiyor olabilir.');
        }
        @chmod($f, 0600);
        @unlink(self::cacheFile());
    }

    public static function deleteKey(): void
    {
        @unlink(self::keyFile());
        @unlink(self::cacheFile());
    }

    public static function statusUrl(): string
    {
        $host = (string)($_SERVER['HTTP_HOST'] ?? 'alan-adin');
        return (is_https() ? 'https' : 'http') . '://' . $host . base_path() . 'durum.php';
    }

    // ---------- Aktivite kaydı (uygulama içinden yazılır) ----------

    /** Bir ajanın yaptığı işi kaydeder. $text birinci ağızdan yazılır. */
    public static function log(string $agent, string $text, string $status = 'ok'): void
    {
        try {
            Store::update('ofis_aktivite', static function (array &$ev) use ($agent, $text, $status): void {
                $ev[] = ['t' => now()->format('c'), 'a' => $agent, 'm' => str_limit($text, 160), 's' => $status];
                $cut = now()->modify('-' . self::KEEP_DAYS . ' days')->format('c');
                $ev = array_values(array_filter($ev, static fn($e) => $e['t'] >= $cut));
                if (count($ev) > self::MAX_EVENTS) {
                    $ev = array_slice($ev, -self::MAX_EVENTS);
                }
            });
        } catch (\Throwable) {
            // Kayıt hatası asıl işi bozmasın.
        }
    }

    /** Ajanlar arası gerçek mesaj (yedeğe devretme, tartışma). */
    public static function message(string $from, string $to, string $text): void
    {
        try {
            Store::update('ofis_sohbet', static function (array &$list) use ($from, $to, $text): void {
                $list[] = ['t' => now()->format('c'), 'kimden' => $from, 'kime' => $to, 'metin' => str_limit($text, 200)];
                $list = array_slice($list, -50);
            });
        } catch (\Throwable) {
        }
    }

    public static function busy(string $agent, bool $on): void
    {
        try {
            Store::update('ofis_mesgul', static function (array &$b) use ($agent, $on): void {
                if ($on) {
                    $b[$agent] = time();
                } else {
                    unset($b[$agent]);
                }
            });
        } catch (\Throwable) {
        }
    }

    // ---------- durum.php ----------

    public static function serve(): never
    {
        date_default_timezone_set('Europe/Istanbul');
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        try {
            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
                self::out(['ok' => false, 'hata' => 'yalnizca_get'], 405);
            }
            $expected = self::readKey();
            $given = $_SERVER['HTTP_X_OFIS_ANAHTAR'] ?? '';
            if ($expected === '' || !is_string($given) || !hash_equals($expected, $given)) {
                self::out(['ok' => false, 'hata' => 'yetkisiz'], 401);
            }
            $cache = self::cacheFile();
            if (is_file($cache) && time() - (int)filemtime($cache) < self::CACHE_SECONDS) {
                $raw = @file_get_contents($cache);
                if ($raw !== false && $raw !== '') {
                    http_response_code(200);
                    echo $raw;
                    exit;
                }
            }
            if (!Store::exists('config')) {
                self::out(['ok' => false, 'hata' => 'kurulum_yok'], 503);
            }
            $json = json_encode(self::build(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $tmp = $cache . '.' . bin2hex(random_bytes(4)) . '.tmp';
            if (@file_put_contents($tmp, $json) !== false) {
                @rename($tmp, $cache) || @unlink($tmp);
            }
            http_response_code(200);
            echo $json;
            exit;
        } catch (\Throwable $e) {
            error_log('Vexa durum: ' . $e->getMessage());
            self::out(['ok' => false, 'hata' => 'ic_hata'], 500);
        }
    }

    private static function out(array $data, int $code): never
    {
        http_response_code($code);
        echo json_encode($data, JSON_UNESCAPED_UNICODE);
        exit;
    }

    /** Ofisin okuyacağı durum. Sadece okur; hiçbir kaydı değiştirmez. */
    public static function build(): array
    {
        $now = now();
        $today = $now->format('Y-m-d');
        $ad = Context::ownerName();
        $events = Store::read('ofis_aktivite');
        $busy = Store::read('ofis_mesgul');
        $byAgent = [];
        foreach ($events as $e) {
            $byAgent[$e['a']][] = $e;
        }
        $isBusy = static fn(string $a): bool => isset($busy[$a]) && time() - $busy[$a] < self::BUSY_STALE;
        $todayLines = static function (string $a) use ($byAgent, $today): array {
            $out = [];
            foreach ($byAgent[$a] ?? [] as $e) {
                if (substr($e['t'], 0, 10) === $today) {
                    $out[] = substr($e['t'], 11, 5) . ' ' . $e['m'];
                }
            }
            return array_slice($out, -20);
        };
        $last = static fn(string $a): ?array => isset($byAgent[$a]) ? end($byAgent[$a]) : null;
        $recent = static fn(?array $e): bool => $e !== null && $now->getTimestamp() - strtotime($e['t']) < 600;
        $stamp = static fn(?array $e): ?string => $e ? date('Y-m-d H:i:s', strtotime($e['t'])) : null;

        $groups = [];

        // ----- Vexa Asistan ekibi -----
        $agents = [];

        // Vexa (sohbet)
        $e = $last('vexa');
        $cfg = Store::read('config');
        $onb = ($cfg['onboarding'] ?? 'devam') !== 'bitti';
        $msgs = array_filter(Store::read('messages'), static fn($m) => $m['role'] === 'user' && substr($m['at'], 0, 10) === $today);
        $chainCount = count(Providers::chain());
        if ($isBusy('vexa')) {
            [$durum, $suAn] = ['calisiyor', "$ad ile konuşuyorum, cevabımı hazırlıyorum."];
        } elseif ($e && $e['s'] === 'hata' && $recent($e)) {
            [$durum, $suAn] = ['hata', 'Son mesaja cevap veremedim, hiçbir yapay zekâ yanıt vermedi.'];
        } elseif ($chainCount === 0) {
            [$durum, $suAn] = ['hata', 'Bağlı yapay zekâ yok, konuşamıyorum. Ayarlardan eklenmesini bekliyorum.'];
        } elseif ($recent($e)) {
            [$durum, $suAn] = ['basari', "$ad ile az önce konuştuk, şimdi yeni mesajını bekliyorum."];
        } else {
            [$durum, $suAn] = ['bekliyor', count($msgs) ? "Bugün $ad ile " . count($msgs) . ' kez konuştuk, yeni mesajını bekliyorum.' : "$ad'in yazmasını bekliyorum."];
        }
        $agents[] = self::agent('vexa', 'Vexa', $durum, null, $suAn, $todayLines('vexa'),
            $onb ? "$ad'i tanımaya devam edeceğim." : null, $stamp($e));

        // Planlayıcı
        $items = Data::itemsBetween($today, $today);
        $blocks = Data::programFor($today);
        $all = array_merge($items, $blocks);
        $done = count(array_filter($all, static fn($x) => $x['durum'] === 'tamam'));
        $overdue = count(Data::overdueOpen($today));
        $next = null;
        $hm = $now->format('H:i');
        foreach ($all as $x) {
            if ($x['durum'] === 'acik' && ($x['saat'] ?? '') >= $hm && ($next === null || $x['saat'] < $next['saat'])) {
                $next = $x;
            }
        }
        $e = $last('planlayici');
        $durum = $recent($e) ? 'basari' : ($overdue > 0 ? 'uyari' : 'bekliyor');
        $suAn = $all
            ? "Bugünün planını takip ediyorum: " . count($all) . " işin $done tanesi tamam."
            : 'Bugün için planlanmış iş yok, yeni iş eklenmesini bekliyorum.';
        if ($overdue > 0) {
            $suAn .= " Sonucu bilinmeyen $overdue eski iş var.";
        }
        $agents[] = self::agent('planlayici', 'Planlayıcı', $durum, $all ? (int)round($done * 100 / count($all)) : null, $suAn,
            $todayLines('planlayici'), $next ? "{$next['saat']} {$next['baslik']}" : null, $stamp($e));

        // Alışkanlık takipçisi
        $habits = Data::habits();
        $logs = Data::habitLogsSince($today);
        $parts = [];
        $met = 0;
        $exceeded = false;
        foreach ($habits as $h) {
            $v = $logs[$h['id']][$today]['deger'] ?? null;
            if ($h['tur'] === 'evet_hayir') {
                $parts[] = $h['ad'] . ' ' . ($v === null ? 'bildirilmedi' : ($v > 0 ? 'yapıldı' : 'yapılmadı'));
                $met += ($v !== null && $v > 0) ? 1 : 0;
                continue;
            }
            $num = $v === null ? '–' : rtrim(rtrim(number_format((float)$v, 2, ',', ''), '0'), ',');
            $goal = $h['hedef'] !== null ? '/' . rtrim(rtrim(number_format((float)$h['hedef'], 2, ',', ''), '0'), ',') : '';
            $parts[] = $h['ad'] . " $num$goal" . ($h['birim'] ? ' ' . $h['birim'] : '');
            if ($v !== null && $h['hedef'] !== null) {
                if ($h['tur'] === 'en_fazla') {
                    $v <= $h['hedef'] ? $met++ : $exceeded = true;
                } elseif ($v >= $h['hedef']) {
                    $met++;
                }
            }
        }
        $e = $last('aliskanlik');
        $agents[] = self::agent('aliskanlik', 'Alışkanlık Takipçisi',
            $exceeded ? 'uyari' : ($recent($e) ? 'basari' : 'bekliyor'),
            $habits ? (int)round($met * 100 / count($habits)) : null,
            $habits ? 'Bugün: ' . implode(', ', $parts) . '.' : 'Henüz takip ettiğim bir alışkanlık yok.',
            $todayLines('aliskanlik'), null, $stamp($e));

        // Hafıza
        $mem = Data::memory();
        $e = $last('hafiza');
        $agents[] = self::agent('hafiza', 'Hafıza', $recent($e) ? 'basari' : 'bekliyor', null,
            "$ad hakkında " . count($mem) . ' bilgi biliyorum.' . ($onb ? ' Tanışma sürüyor, yeni şeyler öğreniyorum.' : ''),
            $todayLines('hafiza'), $onb ? 'Tanışmada eksik kalan konuları öğreneceğim.' : null, $stamp($e));

        // Instagram
        $ig = Store::read('instagram');
        $snaps = $ig['snapshots'] ?? [];
        if ($snaps || isset($byAgent['instagram'])) {
            $snap = $snaps ? end($snaps) : null;
            $e = $last('instagram');
            $age = $snap ? (int)floor(($now->getTimestamp() - strtotime($snap['at'])) / 86400) : null;
            $summary = $ig['last_diff'] ?? null;
            $agents[] = self::agent('instagram', 'Instagram Takipçisi',
                $recent($e) ? 'basari' : ($age !== null && $age > 7 ? 'uyari' : 'bekliyor'), null,
                $snap ? ('Son veriye göre ' . count($snap['followers']) . ' takipçi, ' . count($snap['following']) . ' takip.'
                    . ($summary ? ' Önceki veriden beri ' . $summary['lost'] . ' kişi bıraktı, ' . $summary['gained'] . ' kişi geldi.' : ''))
                    : 'Henüz Instagram verisi yüklenmedi.',
                $todayLines('instagram'),
                $age !== null && $age > 7 ? "Yeni veri bekliyorum, son yükleme $age gün önce." : 'Haftalık yeni veri yüklenmesini bekliyorum.',
                $stamp($e));
        }

        $groups[] = ['grup_id' => 'vexa_asistan', 'grup_adi' => 'Vexa Asistan', 'ajanlar' => $agents];

        // ----- Yapay zekâ ekibi -----
        $ai = [];
        $chainIds = array_values($cfg['ai']['chain'] ?? []);
        $all = Providers::all();
        foreach ($chainIds as $i => $pid) {
            if (!isset($all[$pid])) {
                continue;
            }
            $aid = 'yz_' . $pid;
            $e = $last($aid);
            $model = (string)(($cfg['ai']['models'][$pid] ?? '') ?: $all[$pid]['model']);
            $role = $i === 0 ? 'Ana yapay zekâyım, soruları önce ben cevaplıyorum.' : ($i + 1) . '. sıradayım, öndekiler hata verirse devralıyorum.';
            if ($isBusy($aid)) {
                [$durum, $suAn] = ['calisiyor', 'Şu an bir mesajı cevaplıyorum.'];
            } elseif ($e && $e['s'] === 'hata') {
                [$durum, $suAn] = ['uyari', 'Son denemede hata verdim, işi sıradakine devrettim. ' . $role];
            } elseif ($recent($e)) {
                [$durum, $suAn] = ['basari', 'Az önce bir mesajı cevapladım. ' . $role];
            } else {
                [$durum, $suAn] = ['bekliyor', $role];
            }
            $ai[] = self::agent($aid, $all[$pid]['ad'] . ($model !== '' ? " ($model)" : ''), $durum, null, $suAn,
                $todayLines($aid), null, $stamp($e));
        }
        if ($ai) {
            $groups[] = ['grup_id' => 'yapay_zeka', 'grup_adi' => 'Yapay Zekâ Ekibi', 'ajanlar' => $ai];
        }

        // ----- Sistem -----
        $sys = [];
        $cron = Cron::status();
        $devices = count(Store::read('push_subs'));
        $e = $last('hatirlatici');
        $cronAge = $cron['last_url_run'] ? $now->getTimestamp() - strtotime($cron['last_url_run']) : null;
        $nextR = Cron::nextReminder();
        if ($cronAge === null) {
            [$durum, $suAn] = ['uyari', 'Cron henüz bağlanmadı, zamanında hatırlatma gönderemiyorum.'];
        } elseif ($cronAge > 1800) {
            [$durum, $suAn] = ['hata', 'Cron ' . (int)floor($cronAge / 60) . ' dakikadır beni çağırmadı, hatırlatmalar durdu.'];
        } elseif ($devices === 0) {
            [$durum, $suAn] = ['uyari', 'Çalışıyorum ama bildirim açık bir cihaz yok, hatırlatmaları kimseye gönderemiyorum.'];
        } elseif ($e && $e['s'] === 'hata' && $recent($e)) {
            [$durum, $suAn] = ['uyari', 'Son hatırlatmayı gönderemedim.'];
        } elseif ($recent($e)) {
            [$durum, $suAn] = ['basari', 'Az önce bir hatırlatma gönderdim.'];
        } else {
            [$durum, $suAn] = ['bekliyor', 'Her 5 dakikada bir planı kontrol ediyorum, ' . $devices . ' cihaza bildirim gönderebilirim.'];
        }
        $sys[] = self::agent('hatirlatici', 'Hatırlatıcı', $durum, null, $suAn, $todayLines('hatirlatici'),
            $nextR ? "Sıradaki hatırlatma: $nextR" : null, $stamp($e) ?? ($cron['last_url_run'] ? date('Y-m-d H:i:s', strtotime($cron['last_url_run'])) : null));
        $e = $last('guncelleyici');
        $sys[] = self::agent('guncelleyici', 'Güncelleyici', $recent($e) ? 'basari' : 'bekliyor', null,
            'Sürüm ' . VEXA_VERSION . ' kurulu, yeni güncelleme paketi bekliyorum.', $todayLines('guncelleyici'), null, $stamp($e));
        $groups[] = ['grup_id' => 'sistem', 'grup_adi' => 'Sistem', 'ajanlar' => $sys];

        $out = ['ok' => true, 'surum' => 1, 'zaman' => $now->format('Y-m-d H:i:s'), 'gruplar' => $groups];

        // ----- Metrikler -----
        $weekDone = 0;
        $weekAll = 0;
        for ($i = 0; $i < 7; $i++) {
            foreach (Data::programFor($now->modify("-$i days")->format('Y-m-d')) as $b) {
                if ($i === 0 && $b['durum'] === 'acik') {
                    continue; // bugünün henüz sonuçlanmamış blokları sayılmaz
                }
                $weekAll++;
                $weekDone += $b['durum'] === 'tamam' ? 1 : 0;
            }
        }
        $out['metrikler'] = array_values(array_filter([
            ['ad' => 'Bugünkü mesaj', 'deger' => count($msgs), 'birim' => 'adet'],
            ['ad' => 'Bugün tamamlanan iş', 'deger' => $done, 'birim' => 'adet'],
            $weekAll ? ['ad' => 'Program uyumu (7 gün)', 'deger' => (int)round($weekDone * 100 / $weekAll), 'birim' => '%'] : null,
            ['ad' => 'Hafızadaki bilgi', 'deger' => count($mem), 'birim' => 'adet'],
        ]));

        // ----- Ajanlar arası mesajlar -----
        $chat = array_slice(Store::read('ofis_sohbet'), -20);
        if ($chat) {
            $out['sohbet'] = array_map(static fn($m) => [
                'saat' => date('H:i', strtotime($m['t'])), 'kimden' => $m['kimden'], 'kime' => $m['kime'], 'metin' => $m['metin'],
            ], $chat);
        }

        // ----- Günlük özet (burada üretilmez, sadece okunur) -----
        $sum = Store::read('ofis_ozet');
        if (!empty($sum['tarih']) && !empty($sum['ajanlar'])) {
            $out['gunluk_ozet'] = ['tarih' => $sum['tarih'], 'ajanlar' => $sum['ajanlar']];
        }
        return $out;
    }

    private static function agent(string $id, string $name, string $durum, ?int $progress, string $now, array $today, ?string $next, ?string $updated): array
    {
        return [
            'ajan_id' => $id,
            'ajan_adi' => $name,
            'durum' => $durum,
            'ilerleme' => $progress,
            'su_an' => $now,
            'bugun' => $today,
            'siradaki' => $next,
            'son_guncelleme' => $updated,
        ];
    }

    // ---------- Günlük özet: günde en fazla 1 kez, istek bittikten sonra ----------

    /** Özetin üretilmesi gereken gün (21:00'den önce dünün özeti); gerek yoksa null. */
    private static function summaryTarget(): ?string
    {
        $now = now();
        $target = (int)$now->format('H') >= 21 ? $now->format('Y-m-d') : $now->modify('-1 day')->format('Y-m-d');
        $sum = Store::read('ofis_ozet');
        if (($sum['denenen'] ?? '') >= $target || !Store::read('ofis_aktivite') || !Providers::chain()) {
            return null;
        }
        return $target;
    }

    /** Günde en fazla bir deneme: işaret önce yazılır, başarısız olsa da aynı gün tekrar denenmez. */
    private static function claimSummary(string $target): bool
    {
        return Store::update('ofis_ozet', static function (array &$s) use ($target): bool {
            if (($s['denenen'] ?? '') >= $target) {
                return false;
            }
            $s['denenen'] = $target;
            return true;
        });
    }

    /** Cron'dan: gerekiyorsa özeti hemen üretir. */
    public static function dailySummaryNow(): bool
    {
        $target = self::summaryTarget();
        if ($target === null || !self::claimSummary($target)) {
            return false;
        }
        return self::generateSummary($target);
    }

    /** Cron yoksa yedek yol: uygulamanın bir isteği bittikten sonra, yanıt gönderilince üretir. */
    public static function scheduleDailySummary(): void
    {
        register_shutdown_function(static function (): void {
            try {
                $target = self::summaryTarget();
                if ($target === null) {
                    return;
                }
                // Kullanıcı beklemesin: yanıt önce gönderilsin. Bu mümkün değilse cron'a bırak.
                if (function_exists('fastcgi_finish_request')) {
                    fastcgi_finish_request();
                } elseif (function_exists('litespeed_finish_request')) {
                    litespeed_finish_request();
                } else {
                    return;
                }
                ignore_user_abort(true);
                @set_time_limit(180);
                if (self::claimSummary($target)) {
                    self::generateSummary($target);
                }
            } catch (\Throwable $e) {
                error_log('Vexa özet: ' . $e->getMessage());
            }
        });
    }

    public static function generateSummary(string $date): bool
    {
        $lines = [];
        foreach (Store::read('ofis_aktivite') as $e) {
            if (substr($e['t'], 0, 10) === $date) {
                $lines[$e['a']][] = substr($e['t'], 11, 5) . ' ' . $e['m'];
            }
        }
        if (!$lines) {
            return false;
        }
        $names = ['vexa' => 'Vexa (sohbet asistanı)', 'planlayici' => 'Planlayıcı', 'aliskanlik' => 'Alışkanlık Takipçisi',
            'hafiza' => 'Hafıza', 'instagram' => 'Instagram Takipçisi', 'guncelleyici' => 'Güncelleyici', 'hatirlatici' => 'Hatırlatıcı'];
        $text = "Tarih: $date\n";
        foreach ($lines as $a => $ls) {
            $text .= "\n## $a — " . ($names[$a] ?? (str_starts_with($a, 'yz_') ? 'yapay zekâ ' . substr($a, 3) : $a)) . "\n"
                . implode("\n", array_slice($ls, -30)) . "\n";
        }
        $system = ['Sen bir ofis raporu yazarısın. Her ajan için, o ajanın ağzından, birinci tekil şahısla, doğal Türkçe, 1-2 cümlelik bir gün sonu özeti yaz. '
            . 'Yalnızca verilen kayıtlara dayan, uydurma. Kişisel ayrıntıları (sağlık, ilişkiler) genel tut. '
            . 'Çıktı yalnızca JSON olsun: {"ajan_id": "özet", ...}. Başka hiçbir şey yazma.', ''];
        $history = [['role' => 'user', 'content' => $text]];
        foreach (Providers::chain() as $p) {
            try {
                [$url, $headers, $body] = $p['type'] === 'anthropic'
                    ? Anthropic::single($p, $system, $history)
                    : OpenAiCompat::single($p, $system, $history);
                [$code, $res] = Http::post($url, $headers, $body, 60);
                $reply = $p['type'] === 'anthropic' ? Anthropic::parse($code, $res) : OpenAiCompat::parse($code, $res);
                $reply = trim(preg_replace('/^```(?:json)?|```$/m', '', $reply) ?? $reply);
                $data = json_decode($reply, true);
                if (!is_array($data)) {
                    continue;
                }
                $clean = [];
                foreach ($data as $k => $v) {
                    if (isset($lines[$k]) && is_string($v) && trim($v) !== '') {
                        $clean[$k] = str_limit($v, 300);
                    }
                }
                if ($clean) {
                    Store::update('ofis_ozet', static function (array &$s) use ($date, $clean): void {
                        $s['tarih'] = $date;
                        $s['ajanlar'] = $clean;
                    });
                    return true;
                }
            } catch (\Throwable) {
                // sıradaki yapay zekâyı dene
            }
        }
        return false;
    }
}
