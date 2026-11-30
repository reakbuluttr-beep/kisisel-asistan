<?php
declare(strict_types=1);

namespace Vexa;

defined('VEXA') || exit;

/**
 * Plan, alışkanlık ve hafıza kayıtlarının tek giriş noktası.
 * Hem ekranlar (Api) hem yapay zekâ araçları (Tools) burayı kullanır.
 */
final class Data
{
    public const ITEM_TYPES = ['gorev', 'randevu', 'ayak_isi'];
    public const ITEM_STATUS = ['acik', 'tamam', 'kismen', 'yapilmadi'];
    public const HABIT_TYPES = ['en_az', 'en_fazla', 'evet_hayir'];

    // ---------- Plan ----------

    public static function items(): array
    {
        return Store::read('items');
    }

    /** Tarih aralığındaki (dahil) öğeler, saate göre sıralı. */
    public static function itemsBetween(string $from, string $to): array
    {
        $list = array_filter(self::items(), static fn($i) => $i['tarih'] !== null && $i['tarih'] >= $from && $i['tarih'] <= $to);
        return self::sortItems($list);
    }

    /** Tarihsiz ve hâlâ açık olan işler (alışveriş, aranacak kişi vb.). */
    public static function undatedOpen(): array
    {
        return self::sortItems(array_filter(self::items(), static fn($i) => $i['tarih'] === null && $i['durum'] === 'acik'));
    }

    /** Tarihi geçmiş ama durumu hâlâ açık olanlar. */
    public static function overdueOpen(string $today): array
    {
        return self::sortItems(array_filter(self::items(), static fn($i) => $i['tarih'] !== null && $i['tarih'] < $today && $i['durum'] === 'acik'));
    }

    private static function sortItems(array $list): array
    {
        usort($list, static fn($a, $b) => [$a['tarih'] ?? '9999', $a['saat'] ?? '99:99', $a['created_at']]
            <=> [$b['tarih'] ?? '9999', $b['saat'] ?? '99:99', $b['created_at']]);
        return array_values($list);
    }

    public static function saveItem(array $in, ?string $id = null): array
    {
        return Store::update('items', static function (array &$items) use ($in, $id): array {
            $idx = null;
            if ($id !== null) {
                foreach ($items as $k => $it) {
                    if ($it['id'] === $id) {
                        $idx = $k;
                        break;
                    }
                }
                if ($idx === null) {
                    throw new UserError('Plan öğesi bulunamadı.');
                }
            }
            $item = $idx !== null ? $items[$idx] : [
                'id' => new_id(),
                'baslik' => '',
                'tur' => 'gorev',
                'tarih' => null,
                'saat' => null,
                'sure_dk' => null,
                'durum' => 'acik',
                'not' => '',
                'created_at' => now()->format('c'),
            ];
            $item = self::applyItemFields($item, $in);
            if ($item['baslik'] === '') {
                throw new UserError('Plan öğesinin başlığı boş olamaz.');
            }
            $item['updated_at'] = now()->format('c');
            if ($idx !== null) {
                $items[$idx] = $item;
            } else {
                $items[] = $item;
            }
            return $item;
        });
    }

    private static function applyItemFields(array $item, array $in): array
    {
        if (array_key_exists('baslik', $in)) {
            $item['baslik'] = str_limit((string)$in['baslik'], 200);
        }
        if (array_key_exists('tur', $in)) {
            if (!in_array($in['tur'], self::ITEM_TYPES, true)) {
                throw new UserError('Geçersiz tür. Olabilecekler: ' . implode(', ', self::ITEM_TYPES));
            }
            $item['tur'] = $in['tur'];
        }
        if (array_key_exists('tarih', $in)) {
            $t = $in['tarih'] === '' ? null : $in['tarih'];
            if ($t !== null && !valid_date($t)) {
                throw new UserError('Tarih YYYY-AA-GG biçiminde olmalı.');
            }
            $item['tarih'] = $t;
        }
        if (array_key_exists('saat', $in)) {
            $s = $in['saat'] === '' ? null : $in['saat'];
            if ($s !== null && !valid_time($s)) {
                throw new UserError('Saat SS:DD biçiminde olmalı.');
            }
            $item['saat'] = $s;
        }
        if (array_key_exists('sure_dk', $in)) {
            $d = $in['sure_dk'];
            $item['sure_dk'] = ($d === null || $d === '') ? null : max(0, min(1440, (int)$d));
        }
        if (array_key_exists('durum', $in)) {
            if (!in_array($in['durum'], self::ITEM_STATUS, true)) {
                throw new UserError('Geçersiz durum. Olabilecekler: ' . implode(', ', self::ITEM_STATUS));
            }
            $item['durum'] = $in['durum'];
        }
        if (array_key_exists('not', $in)) {
            $item['not'] = str_limit((string)$in['not'], 1000);
        }
        return $item;
    }

    public static function deleteItem(string $id): array
    {
        return Store::update('items', static function (array &$items) use ($id): array {
            foreach ($items as $k => $it) {
                if ($it['id'] === $id) {
                    unset($items[$k]);
                    $items = array_values($items);
                    return $it;
                }
            }
            throw new UserError('Plan öğesi bulunamadı.');
        });
    }

    // ---------- Alışkanlıklar ----------

    public static function habits(bool $onlyActive = true): array
    {
        $list = Store::read('habits');
        if ($onlyActive) {
            $list = array_values(array_filter($list, static fn($h) => $h['aktif']));
        }
        return $list;
    }

    public static function findHabit(string $idOrName): ?array
    {
        $needle = mb_strtolower(trim($idOrName));
        foreach (self::habits(false) as $h) {
            if ($h['id'] === $idOrName) {
                return $h;
            }
        }
        foreach (self::habits() as $h) {
            if (mb_strtolower($h['ad']) === $needle) {
                return $h;
            }
        }
        return null;
    }

    public static function saveHabit(array $in, ?string $id = null): array
    {
        return Store::update('habits', static function (array &$habits) use ($in, $id): array {
            $idx = null;
            if ($id !== null) {
                foreach ($habits as $k => $h) {
                    if ($h['id'] === $id) {
                        $idx = $k;
                        break;
                    }
                }
                if ($idx === null) {
                    throw new UserError('Alışkanlık bulunamadı.');
                }
            }
            $h = $idx !== null ? $habits[$idx] : [
                'id' => new_id(),
                'ad' => '',
                'tur' => 'en_az',
                'hedef' => null,
                'birim' => '',
                'aktif' => true,
                'created_at' => now()->format('c'),
            ];
            if (array_key_exists('ad', $in)) {
                $h['ad'] = str_limit((string)$in['ad'], 60);
            }
            if (array_key_exists('tur', $in)) {
                if (!in_array($in['tur'], self::HABIT_TYPES, true)) {
                    throw new UserError('Geçersiz alışkanlık türü. Olabilecekler: ' . implode(', ', self::HABIT_TYPES));
                }
                $h['tur'] = $in['tur'];
            }
            if (array_key_exists('hedef', $in)) {
                $h['hedef'] = ($in['hedef'] === null || $in['hedef'] === '') ? null : (float)$in['hedef'];
            }
            if (array_key_exists('birim', $in)) {
                $h['birim'] = str_limit((string)$in['birim'], 20);
            }
            if (array_key_exists('aktif', $in)) {
                $h['aktif'] = (bool)$in['aktif'];
            }
            if ($h['ad'] === '') {
                throw new UserError('Alışkanlığın adı boş olamaz.');
            }
            if ($h['tur'] === 'evet_hayir') {
                $h['hedef'] = null;
                $h['birim'] = '';
            }
            $h['updated_at'] = now()->format('c');
            if ($idx !== null) {
                $habits[$idx] = $h;
            } else {
                $habits[] = $h;
            }
            return $h;
        });
    }

    /**
     * Günlük değer kaydı. $mode 'ayarla' değeri doğrudan yazar,
     * 'ekle' mevcut değere ekler (ör. "bir sigara daha").
     */
    public static function logHabit(string $habitId, string $date, float $value, string $mode = 'ayarla', ?string $note = null): array
    {
        if (!valid_date($date)) {
            throw new UserError('Tarih YYYY-AA-GG biçiminde olmalı.');
        }
        $habit = self::findHabit($habitId);
        if ($habit === null) {
            throw new UserError('Alışkanlık bulunamadı.');
        }
        return Store::update('habit_logs', static function (array &$logs) use ($habit, $date, $value, $mode, $note): array {
            foreach ($logs as $k => $l) {
                if ($l['habit_id'] === $habit['id'] && $l['tarih'] === $date) {
                    $logs[$k]['deger'] = max(0, $mode === 'ekle' ? $l['deger'] + $value : $value);
                    if ($note !== null) {
                        $logs[$k]['not'] = str_limit($note, 300);
                    }
                    $logs[$k]['updated_at'] = now()->format('c');
                    return $logs[$k];
                }
            }
            $log = [
                'id' => new_id(),
                'habit_id' => $habit['id'],
                'tarih' => $date,
                'deger' => max(0, $value),
                'not' => $note !== null ? str_limit($note, 300) : '',
                'updated_at' => now()->format('c'),
            ];
            $logs[] = $log;
            return $log;
        });
    }

    /** habit_id => [tarih => kayıt] */
    public static function habitLogsSince(string $from): array
    {
        $out = [];
        foreach (Store::read('habit_logs') as $l) {
            if ($l['tarih'] >= $from) {
                $out[$l['habit_id']][$l['tarih']] = $l;
            }
        }
        return $out;
    }

    // ---------- Hafıza ----------

    public static function memory(): array
    {
        return Store::read('memory');
    }

    public static function saveMemory(string $text, string $category = 'genel', ?string $id = null): array
    {
        $text = str_limit($text, 500);
        if ($text === '') {
            throw new UserError('Hafıza kaydı boş olamaz.');
        }
        $category = str_limit($category !== '' ? $category : 'genel', 30);
        return Store::update('memory', static function (array &$mem) use ($text, $category, $id): array {
            if ($id !== null) {
                foreach ($mem as $k => $m) {
                    if ($m['id'] === $id) {
                        $mem[$k]['metin'] = $text;
                        $mem[$k]['kategori'] = $category;
                        $mem[$k]['updated_at'] = now()->format('c');
                        return $mem[$k];
                    }
                }
                throw new UserError('Hafıza kaydı bulunamadı.');
            }
            $m = [
                'id' => new_id(),
                'metin' => $text,
                'kategori' => $category,
                'created_at' => now()->format('c'),
                'updated_at' => now()->format('c'),
            ];
            $mem[] = $m;
            return $m;
        });
    }

    public static function deleteMemory(string $id): array
    {
        return Store::update('memory', static function (array &$mem) use ($id): array {
            foreach ($mem as $k => $m) {
                if ($m['id'] === $id) {
                    unset($mem[$k]);
                    $mem = array_values($mem);
                    return $m;
                }
            }
            throw new UserError('Hafıza kaydı bulunamadı.');
        });
    }

    // ---------- Haftalık program ----------

    public const DAY_SHORT = [1 => 'Pzt', 2 => 'Sal', 3 => 'Çar', 4 => 'Per', 5 => 'Cum', 6 => 'Cmt', 7 => 'Paz'];
    public const BLOCK_STATUS = ['acik', 'tamam', 'kismen', 'yapilmadi'];

    public static function program(): array
    {
        $list = array_values(array_filter(Store::read('program'), static fn($b) => $b['aktif']));
        usort($list, static fn($a, $b) => [$a['saat'] ?? '99:99', $a['created_at']] <=> [$b['saat'] ?? '99:99', $b['created_at']]);
        return $list;
    }

    /** Verilen tarihin haftanın gününe düşen bloklar, o günkü durumlarıyla. */
    public static function programFor(string $date): array
    {
        $dow = (int)(new \DateTimeImmutable($date))->format('N');
        $marks = Store::read('program_marks');
        $out = [];
        foreach (self::program() as $b) {
            if (in_array($dow, $b['gunler'], true)) {
                $b['durum'] = $marks[$b['id'] . '_' . $date]['durum'] ?? 'acik';
                $b['tarih'] = $date;
                $out[] = $b;
            }
        }
        return $out;
    }

    public static function saveBlock(array $in, ?string $id = null): array
    {
        return Store::update('program', static function (array &$list) use ($in, $id): array {
            $idx = null;
            if ($id !== null) {
                foreach ($list as $k => $b) {
                    if ($b['id'] === $id) {
                        $idx = $k;
                        break;
                    }
                }
                if ($idx === null) {
                    throw new UserError('Program bloğu bulunamadı.');
                }
            }
            $b = $idx !== null ? $list[$idx] : [
                'id' => new_id(),
                'baslik' => '',
                'alan' => 'genel',
                'gunler' => [],
                'saat' => null,
                'sure_dk' => null,
                'not' => '',
                'aktif' => true,
                'created_at' => now()->format('c'),
            ];
            if (array_key_exists('baslik', $in)) {
                $b['baslik'] = str_limit((string)$in['baslik'], 120);
            }
            if (array_key_exists('alan', $in)) {
                $b['alan'] = str_limit((string)$in['alan'], 30) ?: 'genel';
            }
            if (array_key_exists('gunler', $in)) {
                $b['gunler'] = self::parseDays($in['gunler']);
            }
            if (array_key_exists('saat', $in)) {
                $s = $in['saat'] === '' ? null : $in['saat'];
                if ($s !== null && !valid_time($s)) {
                    throw new UserError('Saat SS:DD biçiminde olmalı.');
                }
                $b['saat'] = $s;
            }
            if (array_key_exists('sure_dk', $in)) {
                $d = $in['sure_dk'];
                $b['sure_dk'] = ($d === null || $d === '') ? null : max(0, min(1440, (int)$d));
            }
            if (array_key_exists('not', $in)) {
                $b['not'] = str_limit((string)$in['not'], 300);
            }
            if ($b['baslik'] === '') {
                throw new UserError('Program bloğunun başlığı boş olamaz.');
            }
            if (!$b['gunler']) {
                throw new UserError('Program bloğu için en az bir gün seç.');
            }
            $b['updated_at'] = now()->format('c');
            if ($idx !== null) {
                $list[$idx] = $b;
            } else {
                $list[] = $b;
            }
            return $b;
        });
    }

    /** [1,3,5], "1,3,5", ["Pzt","Çar"] veya "her gün" kabul eder. */
    public static function parseDays(mixed $v): array
    {
        $names = ['pzt' => 1, 'pazartesi' => 1, 'sal' => 2, 'salı' => 2, 'çar' => 3, 'çarşamba' => 3, 'per' => 4, 'perşembe' => 4,
            'cum' => 5, 'cuma' => 5, 'cmt' => 6, 'cumartesi' => 6, 'paz' => 7, 'pazar' => 7];
        if (is_string($v)) {
            $low = mb_strtolower(trim($v));
            if (in_array($low, ['her gün', 'hergün', 'hepsi', 'günlük'], true)) {
                return [1, 2, 3, 4, 5, 6, 7];
            }
            if ($low === 'hafta içi') {
                return [1, 2, 3, 4, 5];
            }
            if ($low === 'hafta sonu') {
                return [6, 7];
            }
            $v = preg_split('/[\s,]+/', $low, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        }
        $out = [];
        foreach ((array)$v as $d) {
            if (is_numeric($d) && (int)$d >= 1 && (int)$d <= 7) {
                $out[] = (int)$d;
            } elseif (is_string($d) && isset($names[mb_strtolower(trim($d))])) {
                $out[] = $names[mb_strtolower(trim($d))];
            } else {
                throw new UserError('Günler 1 (Pazartesi) ile 7 (Pazar) arası sayılar olmalı.');
            }
        }
        $out = array_values(array_unique($out));
        sort($out);
        return $out;
    }

    public static function deleteBlock(string $id): array
    {
        return Store::update('program', static function (array &$list) use ($id): array {
            foreach ($list as $k => $b) {
                if ($b['id'] === $id) {
                    $list[$k]['aktif'] = false; // geçmiş kayıtlar anlamını korusun
                    $list[$k]['updated_at'] = now()->format('c');
                    return $list[$k];
                }
            }
            throw new UserError('Program bloğu bulunamadı.');
        });
    }

    public static function markBlock(string $id, string $date, string $status, ?string $note = null): array
    {
        if (!valid_date($date)) {
            throw new UserError('Tarih YYYY-AA-GG biçiminde olmalı.');
        }
        if (!in_array($status, self::BLOCK_STATUS, true)) {
            throw new UserError('Geçersiz durum. Olabilecekler: ' . implode(', ', self::BLOCK_STATUS));
        }
        $block = null;
        foreach (Store::read('program') as $b) {
            if ($b['id'] === $id) {
                $block = $b;
            }
        }
        if ($block === null) {
            throw new UserError('Program bloğu bulunamadı.');
        }
        Store::update('program_marks', static function (array &$marks) use ($id, $date, $status, $note): void {
            $key = $id . '_' . $date;
            if ($status === 'acik') {
                unset($marks[$key]);
                return;
            }
            $marks[$key] = ['durum' => $status, 'not' => $note !== null ? str_limit($note, 300) : ($marks[$key]['not'] ?? ''),
                'updated_at' => now()->format('c')];
            // 120 günden eski işaretleri temizle
            $cut = now()->modify('-120 days')->format('Y-m-d');
            foreach (array_keys($marks) as $k) {
                if (substr($k, -10) < $cut) {
                    unset($marks[$k]);
                }
            }
        });
        $block['durum'] = $status;
        $block['tarih'] = $date;
        return $block;
    }

    public static function daysLabel(array $days): string
    {
        if ($days === [1, 2, 3, 4, 5, 6, 7]) {
            return 'Her gün';
        }
        if ($days === [1, 2, 3, 4, 5]) {
            return 'Hafta içi';
        }
        if ($days === [6, 7]) {
            return 'Hafta sonu';
        }
        return implode(', ', array_map(static fn($d) => self::DAY_SHORT[$d], $days));
    }

    // ---------- Sohbet geçmişi ----------

    public static function messages(int $limit = 100): array
    {
        $all = Store::read('messages');
        return array_slice($all, -$limit);
    }

    public static function appendMessages(array $new): void
    {
        Store::update('messages', static function (array &$all) use ($new): void {
            foreach ($new as $m) {
                $all[] = $m;
            }
            if (count($all) > 400) {
                $all = array_slice($all, -400);
            }
        });
    }
}
