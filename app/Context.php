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
