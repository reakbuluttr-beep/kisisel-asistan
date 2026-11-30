<?php
declare(strict_types=1);

namespace Vexa;

defined('VEXA') || exit;

/** Yapay zekâya her mesajda verilen sistem talimatı ve güncel bağlam. */
final class Context
{
    public static function ownerName(): string
    {
        $cfg = Store::read('config');
        $n = trim((string)($cfg['owner_name'] ?? ''));
        return $n !== '' ? $n : 'Sahip';
    }

    /**
     * [sabit kişilik metni, değişken güncel bağlam]. Sabit kısım önde durur,
     * böylece destekleyen sağlayıcılarda önbelleğe alınabilir.
     */
    public static function systemParts(): array
    {
        $persona = require __DIR__ . '/prompt.php';
        return [str_replace('{AD}', self::ownerName(), $persona), self::current()];
    }

    public static function current(): string
    {
        $now = now();
        $today = $now->format('Y-m-d');
        $tomorrow = $now->modify('+1 day')->format('Y-m-d');
        $L = [];
        $L[] = '# GÜNCEL BAĞLAM';
        $L[] = 'Şu an: ' . $now->format('Y-m-d') . ' ' . tr_day($now) . ', saat ' . $now->format('H:i')
            . ' (' . date_default_timezone_get() . ')';
        $L[] = 'Yarın: ' . $tomorrow . ' ' . tr_day($now->modify('+1 day'));
        $devices = count(Store::read('push_subs'));
        $cron = Cron::status();
        $ns = Cron::settings();
        $cronOk = $cron['last_url_run'] && time() - strtotime($cron['last_url_run']) < 1800;
        $L[] = 'Bildirimler: ' . ($devices && $cronOk
            ? "açık ($devices cihaz), saatli işler {$ns['once_dk']} dk önce hatırlatılır" . ($ns['aksam'] ? ", akşam kontrolü {$ns['aksam']}" : '')
            : ($devices ? 'cihaz kayıtlı ama cron çalışmıyor, hatırlatma GÖNDERİLEMİYOR' : 'kapalı (hiçbir cihazda açılmamış), hatırlatma GÖNDERİLEMİYOR'));

        $L[] = '';
        $L[] = '## Hafıza';
        $mem = Data::memory();
        if (!$mem) {
            $L[] = '(henüz kayıtlı bilgi yok)';
        }
        foreach ($mem as $m) {
            $L[] = "- [{$m['id']}] ({$m['kategori']}) {$m['metin']}";
        }

        $L[] = '';
        $L[] = '## Tanışma';
        $cfg = Store::read('config');
        if (($cfg['onboarding'] ?? 'devam') === 'bitti') {
            $L[] = 'Tanışma tamamlandı.';
        } else {
            $missing = self::missingTopics($mem);
            $L[] = 'Tanışma DEVAM EDİYOR. Hafızada henüz bilgisi olmayan konular: '
                . ($missing ? implode(', ', $missing) : 'yok (tanışmayı bitirebilirsin)');
        }

        $L[] = '';
        $L[] = '## Haftalık program';
        $program = Data::program();
        if (!$program) {
            $L[] = '(henüz program yok)';
        }
        foreach ($program as $b) {
            $L[] = "- [{$b['id']}] " . Data::daysLabel($b['gunler']) . ' ' . ($b['saat'] ?? 'saatsiz')
                . ($b['sure_dk'] ? " ({$b['sure_dk']} dk)" : '') . " · {$b['alan']}: {$b['baslik']}"
                . ($b['not'] !== '' ? " — not: {$b['not']}" : '');
        }
        if ($program) {
            $L[] = '';
            $L[] = '## Programın son 7 günü';
            $st = ['acik' => 'bildirilmedi', 'tamam' => 'tamam', 'kismen' => 'kısmen', 'yapilmadi' => 'yapılmadı'];
            $rows = [];
            for ($i = 6; $i >= 0; $i--) {
                $d = $now->modify("-$i days")->format('Y-m-d');
                foreach (Data::programFor($d) as $b) {
                    $rows[$b['id']]['ad'] = $b['baslik'];
                    $rows[$b['id']]['g'][] = ($i === 0 ? 'bugün' : substr($d, 5)) . ': ' . $st[$b['durum']];
                }
            }
            foreach ($rows as $id => $r) {
                $L[] = "- [$id] {$r['ad']}: " . implode(' | ', $r['g']);
            }
        }

        $L[] = '';
        $L[] = '## Bugünün planı';
        self::itemLines($L, Data::itemsBetween($today, $today));
        $L[] = '';
        $L[] = '## Yarının planı';
        self::itemLines($L, Data::itemsBetween($tomorrow, $tomorrow));

        $overdue = Data::overdueOpen($today);
        if ($overdue) {
            $L[] = '';
            $L[] = '## Tarihi geçmiş, sonucu bildirilmemiş işler';
            self::itemLines($L, array_slice($overdue, -15), true);
        }
        $undated = Data::undatedOpen();
        if ($undated) {
            $L[] = '';
            $L[] = '## Tarihsiz açık işler';
            self::itemLines($L, $undated);
        }

        $ig = Instagram::contextLine();
        if ($ig !== null) {
            $L[] = '';
            $L[] = '## Instagram';
            $L[] = $ig . ' (Ayrıntılı listeler uygulamadaki Insta sekmesinde.)';
        }

        $L[] = '';
        $L[] = '## Alışkanlıklar (son 7 gün)';
        $habits = Data::habits();
        if (!$habits) {
            $L[] = '(henüz takip edilen alışkanlık yok)';
        }
        $from = $now->modify('-6 days')->format('Y-m-d');
        $logs = Data::habitLogsSince($from);
        foreach ($habits as $h) {
            $L[] = '- [' . $h['id'] . '] ' . $h['ad'] . ' — ' . self::habitGoal($h);
            $days = [];
            for ($i = 6; $i >= 0; $i--) {
                $d = $now->modify("-$i days")->format('Y-m-d');
                $v = $logs[$h['id']][$d]['deger'] ?? null;
                $label = $i === 0 ? 'bugün' : substr($d, 5);
                $days[] = $label . ': ' . ($v === null ? 'bildirilmedi' : self::fmtValue($h, $v));
            }
            $L[] = '  ' . implode(' | ', $days);
        }
        return implode("\n", $L);
    }

    /** Tanışmada sorulacak konular: hafıza kategorisi => okunur ad. */
    public const TOPICS = [
        'is' => 'iş ve çalışma saatleri', 'uyku' => 'uyku düzeni', 'yasam' => 'yaşadığı yer ve kişiler',
        'saglik' => 'sağlık ve kısıtlar', 'yemek' => 'yemek alışkanlıkları', 'spor' => 'spor durumu',
        'kitap' => 'okuma', 'proje' => 'projeler ve uygulama geliştirme', 'sosyal' => 'sosyal hayat',
        'bos_zaman' => 'boş zaman', 'hedef' => 'hedefler',
    ];

    private static function missingTopics(array $mem): array
    {
        $have = [];
        foreach ($mem as $m) {
            $have[self::norm($m['kategori'])] = true;
        }
        $out = [];
        foreach (self::TOPICS as $k => $label) {
            if (!isset($have[$k])) {
                $out[] = "$label ($k)";
            }
        }
        return $out;
    }

    private static function norm(string $s): string
    {
        $s = mb_strtolower(trim($s));
        $s = strtr($s, ['ı' => 'i', 'ş' => 's', 'ğ' => 'g', 'ü' => 'u', 'ö' => 'o', 'ç' => 'c', ' ' => '_', 'â' => 'a', 'î' => 'i']);
        return match ($s) {
            'is_hayati', 'calisma', 'mesai' => 'is',
            'bos', 'hobi', 'hobiler' => 'bos_zaman',
            'kisiler', 'aile' => 'sosyal',
            'okuma' => 'kitap',
            'beslenme' => 'yemek',
            'hedefler' => 'hedef',
            default => $s,
        };
    }

    private static function itemLines(array &$L, array $items, bool $withDate = false): void
    {
        if (!$items) {
            $L[] = '(boş)';
            return;
        }
        $status = ['acik' => 'açık', 'tamam' => 'tamamlandı', 'kismen' => 'kısmen', 'yapilmadi' => 'yapılmadı'];
        $types = ['gorev' => 'görev', 'randevu' => 'randevu', 'ayak_isi' => 'ayak işi'];
        foreach ($items as $i) {
            $when = ($withDate && $i['tarih'] ? $i['tarih'] . ' ' : '') . ($i['saat'] ?? 'saatsiz');
            if ($i['sure_dk']) {
                $when .= " ({$i['sure_dk']} dk)";
            }
            $line = "- [{$i['id']}] $when · {$types[$i['tur']]}: {$i['baslik']} — {$status[$i['durum']]}";
            if ($i['not'] !== '') {
                $line .= " — not: {$i['not']}";
            }
            $L[] = $line;
        }
    }

    public static function habitGoal(array $h): string
    {
        $unit = $h['birim'] !== '' ? ' ' . $h['birim'] : '';
        return match ($h['tur']) {
            'en_az' => $h['hedef'] !== null ? 'hedef: günde en az ' . self::num($h['hedef']) . $unit : 'hedef belirlenmedi (en az türü)' . $unit,
            'en_fazla' => $h['hedef'] !== null ? 'hedef: günde en fazla ' . self::num($h['hedef']) . $unit : 'hedef belirlenmedi (en fazla türü)' . $unit,
            default => 'günlük yapıldı / yapılmadı',
        };
    }

    private static function fmtValue(array $h, float|int $v): string
    {
        if ($h['tur'] === 'evet_hayir') {
            return $v > 0 ? 'yapıldı' : 'yapılmadı';
        }
        return self::num($v) . ($h['birim'] !== '' ? ' ' . $h['birim'] : '');
    }

    private static function num(float|int $v): string
    {
        return rtrim(rtrim(number_format((float)$v, 2, ',', ''), '0'), ',');
    }
}
