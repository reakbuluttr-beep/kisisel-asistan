<?php
declare(strict_types=1);

namespace Vexa;

defined('VEXA') || exit;

/** Yapay zekânın çağırabileceği araçlar: tanımlar ve çalıştırma. */
final class Tools
{
    /** Araç tanımları (JSON Schema). Nesneler stdClass olarak kalsın diye JSON'dan okunur. */
    public static function definitions(): array
    {
        static $defs = null;
        if ($defs !== null) {
            return $defs;
        }
        $json = <<<'JSON'
[
 {"name":"remember","description":"Kullanıcı hakkında kalıcı bir bilgiyi hafızaya kaydeder (rutin, tercih, hedef, önemli kişi, sağlık kısıtı vb.). Geçici durumları kaydetme.",
  "parameters":{"type":"object","properties":{
    "metin":{"type":"string","description":"Kısa ve tek başına anlaşılır bilgi. Ör: 'Hafta içi 09:00-18:00 çalışıyor.'"},
    "kategori":{"type":"string","description":"Şunlardan biri: is, uyku, yasam, saglik, yemek, spor, kitap, proje, sosyal, bos_zaman, hedef, aliskanlik, genel"}},
   "required":["metin"]}},
 {"name":"update_memory","description":"Var olan bir hafıza kaydının metnini değiştirir.",
  "parameters":{"type":"object","properties":{
    "id":{"type":"string","description":"Bağlamdaki hafıza kaydının köşeli parantez içindeki kimliği"},
    "metin":{"type":"string"},
    "kategori":{"type":"string"}},
   "required":["id","metin"]}},
 {"name":"forget","description":"Artık geçerli olmayan bir hafıza kaydını siler.",
  "parameters":{"type":"object","properties":{"id":{"type":"string"}},"required":["id"]}},
 {"name":"add_plan_item","description":"Plana görev, randevu veya ayak işi (alışveriş, aranacak kişi vb.) ekler. Tarihsiz işler için tarih boş bırakılır.",
  "parameters":{"type":"object","properties":{
    "baslik":{"type":"string"},
    "tur":{"type":"string","enum":["gorev","randevu","ayak_isi"]},
    "tarih":{"type":"string","description":"YYYY-AA-GG. Tarihsiz iş için boş bırak."},
    "saat":{"type":"string","description":"SS:DD, 24 saat. Saat yoksa boş bırak."},
    "sure_dk":{"type":"integer","description":"Tahmini süre (dakika)"},
    "not":{"type":"string"}},
   "required":["baslik"]}},
 {"name":"update_plan_item","description":"Plan öğesini günceller: durum (acik, tamam, kismen, yapilmadi), tarih/saat taşıma, başlık veya not değişikliği. Yalnızca değişen alanları gönder.",
  "parameters":{"type":"object","properties":{
    "id":{"type":"string"},
    "durum":{"type":"string","enum":["acik","tamam","kismen","yapilmadi"]},
    "baslik":{"type":"string"},
    "tur":{"type":"string","enum":["gorev","randevu","ayak_isi"]},
    "tarih":{"type":"string","description":"YYYY-AA-GG; tarihi kaldırmak için boş metin"},
    "saat":{"type":"string","description":"SS:DD; saati kaldırmak için boş metin"},
    "sure_dk":{"type":"integer"},
    "not":{"type":"string"}},
   "required":["id"]}},
 {"name":"delete_plan_item","description":"Yanlış eklenmiş veya iptal edilen bir plan öğesini siler. Yapılmayan işleri silme, durumunu 'yapilmadi' yap.",
  "parameters":{"type":"object","properties":{"id":{"type":"string"}},"required":["id"]}},
 {"name":"list_plan_items","description":"Belirli tarih aralığındaki plan öğelerini getirir (bağlamda olmayan günler için).",
  "parameters":{"type":"object","properties":{
    "baslangic":{"type":"string","description":"YYYY-AA-GG"},
    "bitis":{"type":"string","description":"YYYY-AA-GG, en fazla 62 gün sonrası"}},
   "required":["baslangic","bitis"]}},
 {"name":"add_habit","description":"Yeni bir alışkanlık takibi başlatır. tur: en_az (kitap sayfası, adım gibi çok olması iyi olanlar), en_fazla (sigara gibi az olması iyi olanlar), evet_hayir (spor yaptım/yapmadım).",
  "parameters":{"type":"object","properties":{
    "ad":{"type":"string"},
    "tur":{"type":"string","enum":["en_az","en_fazla","evet_hayir"]},
    "hedef":{"type":"number","description":"Günlük hedef sayı (evet_hayir için gerekmez)"},
    "birim":{"type":"string","description":"Ör: adet, sayfa, dakika"}},
   "required":["ad","tur"]}},
 {"name":"update_habit","description":"Alışkanlığın hedefini, birimini veya adını değiştirir ya da takibi bırakır (aktif=false).",
  "parameters":{"type":"object","properties":{
    "id":{"type":"string"},
    "ad":{"type":"string"},
    "hedef":{"type":"number"},
    "birim":{"type":"string"},
    "aktif":{"type":"boolean"}},
   "required":["id"]}},
 {"name":"log_habit","description":"Bir alışkanlığın günlük değerini kaydeder. islem=ayarla günün toplamını yazar (bugün 8 sigara içtim), islem=ekle mevcut değere ekler (bir tane daha içtim). evet_hayir türünde yapıldıysa 1, yapılmadıysa 0.",
  "parameters":{"type":"object","properties":{
    "aliskanlik":{"type":"string","description":"Alışkanlığın kimliği veya adı"},
    "deger":{"type":"number"},
    "islem":{"type":"string","enum":["ayarla","ekle"]},
    "tarih":{"type":"string","description":"YYYY-AA-GG, boşsa bugün"},
    "not":{"type":"string","description":"Ör: tetikleyici, kaç sayfada kaldığı"}},
   "required":["aliskanlik","deger"]}},
 {"name":"set_program_block","description":"Haftalık programa tekrar eden bir blok ekler veya (id verilirse) günceller. Ör: Pzt/Çar/Cum 07:00 45 dk koşu. Kullanıcı programı onaylamadan ekleme.",
  "parameters":{"type":"object","properties":{
    "id":{"type":"string","description":"Güncellenecek bloğun kimliği; yeni blok için boş bırak"},
    "baslik":{"type":"string","description":"Ör: Koşu, Kitap okuma (20 sayfa), Uygulama geliştirme"},
    "alan":{"type":"string","description":"spor, kitap, proje, uyku, sosyal, beslenme, ogrenme, genel gibi"},
    "gunler":{"type":"array","items":{"type":"integer","minimum":1,"maximum":7},"description":"1=Pazartesi … 7=Pazar"},
    "saat":{"type":"string","description":"SS:DD"},
    "sure_dk":{"type":"integer"},
    "not":{"type":"string"}},
   "required":["baslik","gunler"]}},
 {"name":"delete_program_block","description":"Programdan bir bloğu kaldırır.",
  "parameters":{"type":"object","properties":{"id":{"type":"string"}},"required":["id"]}},
 {"name":"mark_program","description":"Bir program bloğunun belirli bir gündeki sonucunu kaydeder: tamam, kismen, yapilmadi (geri almak için acik).",
  "parameters":{"type":"object","properties":{
    "id":{"type":"string"},
    "durum":{"type":"string","enum":["tamam","kismen","yapilmadi","acik"]},
    "tarih":{"type":"string","description":"YYYY-AA-GG, boşsa bugün"},
    "not":{"type":"string"}},
   "required":["id","durum"]}},
 {"name":"finish_onboarding","description":"Tanışma tamamlandığında (temel konular öğrenildiğinde ya da kullanıcı yeterli dediğinde) çağır.",
  "parameters":{"type":"object","properties":{}}},
 {"name":"get_habit_history","description":"Bir alışkanlığın son günlerdeki kayıtlarını getirir (bağlamdaki 7 günden eskisi için).",
  "parameters":{"type":"object","properties":{
    "aliskanlik":{"type":"string"},
    "gun_sayisi":{"type":"integer","description":"En fazla 90"}},
   "required":["aliskanlik"]}}
]
JSON;
        $defs = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        return $defs;
    }

    /**
     * Aracı çalıştırır. Sonuç yapay zekâya geri gönderilir; $actions ise
     * kullanıcıya gösterilecek kısa notlardır.
     */
    public static function run(string $name, array $a, array &$actions): array
    {
        try {
            $before = count($actions);
            $res = self::dispatch($name, $a, $actions);
            foreach (array_slice($actions, $before) as $label) {
                Ofis::log(self::agentFor($name), self::firstPerson($label));
            }
            return $res;
        } catch (UserError $e) {
            return ['ok' => false, 'hata' => $e->getMessage()];
        } catch (\Throwable $e) {
            return ['ok' => false, 'hata' => 'Beklenmeyen hata: ' . $e->getMessage()];
        }
    }

    private static function dispatch(string $name, array $a, array &$actions): array
    {
        $str = static fn(string $k): ?string => isset($a[$k]) && is_scalar($a[$k]) ? trim((string)$a[$k]) : null;
        $today = now()->format('Y-m-d');

        switch ($name) {
            case 'remember':
                $m = Data::saveMemory((string)$str('metin'), (string)($str('kategori') ?? 'genel'));
                $actions[] = 'Hafızaya eklendi: ' . $m['metin'];
                return ['ok' => true, 'kayit' => $m];

            case 'update_memory':
                $m = Data::saveMemory((string)$str('metin'), (string)($str('kategori') ?? 'genel'), (string)$str('id'));
                $actions[] = 'Hafıza güncellendi: ' . $m['metin'];
                return ['ok' => true, 'kayit' => $m];

            case 'forget':
                $m = Data::deleteMemory((string)$str('id'));
                $actions[] = 'Hafızadan silindi: ' . $m['metin'];
                return ['ok' => true];

            case 'add_plan_item':
                $in = self::pick($a, ['baslik', 'tur', 'tarih', 'saat', 'sure_dk', 'not']);
                $it = Data::saveItem($in);
                $actions[] = 'Plana eklendi: ' . self::itemLabel($it);
                return ['ok' => true, 'kayit' => $it];

            case 'update_plan_item':
                $in = self::pick($a, ['baslik', 'tur', 'tarih', 'saat', 'sure_dk', 'not', 'durum']);
                $it = Data::saveItem($in, (string)$str('id'));
                $actions[] = 'Plan güncellendi: ' . self::itemLabel($it);
                return ['ok' => true, 'kayit' => $it];

            case 'delete_plan_item':
                $it = Data::deleteItem((string)$str('id'));
                $actions[] = 'Plandan silindi: ' . $it['baslik'];
                return ['ok' => true];

            case 'list_plan_items':
                $from = (string)$str('baslangic');
                $to = (string)$str('bitis');
                if (!valid_date($from) || !valid_date($to) || $to < $from) {
                    throw new UserError('Tarihler YYYY-AA-GG biçiminde olmalı ve bitiş başlangıçtan sonra olmalı.');
                }
                if ((new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->days > 62) {
                    throw new UserError('En fazla 62 günlük aralık sorgulanabilir.');
                }
                return ['ok' => true, 'ogeler' => Data::itemsBetween($from, $to)];

            case 'add_habit':
                $h = Data::saveHabit(self::pick($a, ['ad', 'tur', 'hedef', 'birim']));
                $actions[] = 'Alışkanlık takibi başladı: ' . $h['ad'];
                return ['ok' => true, 'kayit' => $h];

            case 'update_habit':
                $h = Data::saveHabit(self::pick($a, ['ad', 'hedef', 'birim', 'aktif']), (string)$str('id'));
                $actions[] = $h['aktif'] ? 'Alışkanlık güncellendi: ' . $h['ad'] : 'Takip bırakıldı: ' . $h['ad'];
                return ['ok' => true, 'kayit' => $h];

            case 'log_habit':
                $h = Data::findHabit((string)$str('aliskanlik'));
                if ($h === null) {
                    throw new UserError('Bu adla takip edilen bir alışkanlık yok. Önce add_habit ile oluştur.');
                }
                if (!isset($a['deger']) || !is_numeric($a['deger'])) {
                    throw new UserError('deger sayı olmalı.');
                }
                $date = $str('tarih') ?: $today;
                $mode = $str('islem') === 'ekle' ? 'ekle' : 'ayarla';
                $log = Data::logHabit($h['id'], $date, (float)$a['deger'], $mode, $str('not'));
                $val = $h['tur'] === 'evet_hayir'
                    ? ($log['deger'] > 0 ? 'yapıldı' : 'yapılmadı')
                    : rtrim(rtrim(number_format($log['deger'], 2, ',', ''), '0'), ',') . ($h['birim'] ? ' ' . $h['birim'] : '');
                $actions[] = $h['ad'] . ' (' . ($date === $today ? 'bugün' : $date) . '): ' . $val;
                return ['ok' => true, 'kayit' => $log];

            case 'set_program_block':
                $in = self::pick($a, ['baslik', 'alan', 'gunler', 'saat', 'sure_dk', 'not']);
                $id = $str('id');
                $b = Data::saveBlock($in, $id !== null && $id !== '' ? $id : null);
                $actions[] = 'Programa ' . ($id ? 'güncellendi' : 'eklendi') . ': ' . $b['baslik'] . ' (' . Data::daysLabel($b['gunler'])
                    . ($b['saat'] ? ' ' . $b['saat'] : '') . ')';
                return ['ok' => true, 'kayit' => $b];

            case 'delete_program_block':
                $b = Data::deleteBlock((string)$str('id'));
                $actions[] = 'Programdan çıkarıldı: ' . $b['baslik'];
                return ['ok' => true];

            case 'mark_program':
                $date = $str('tarih') ?: $today;
                $b = Data::markBlock((string)$str('id'), $date, (string)$str('durum'), $str('not'));
                $label = ['acik' => 'geri alındı', 'tamam' => 'tamamlandı ✓', 'kismen' => 'kısmen', 'yapilmadi' => 'yapılmadı'][$b['durum']];
                $actions[] = $b['baslik'] . ' (' . ($date === $today ? 'bugün' : $date) . '): ' . $label;
                return ['ok' => true];

            case 'finish_onboarding':
                Store::update('config', static function (array &$c): void {
                    $c['onboarding'] = 'bitti';
                });
                $actions[] = 'Tanışma tamamlandı';
                return ['ok' => true, 'sonraki_adim' => 'Kullanıcıya haftalık programını hazırlamayı öner. "Programımı hazırla" düğmesine basabileceğini ya da öyle yazabileceğini söyle.'];

            case 'get_habit_history':
                $h = Data::findHabit((string)$str('aliskanlik'));
                if ($h === null) {
                    throw new UserError('Alışkanlık bulunamadı.');
                }
                $days = max(1, min(90, (int)($a['gun_sayisi'] ?? 30)));
                $from = now()->modify('-' . ($days - 1) . ' days')->format('Y-m-d');
                $logs = Data::habitLogsSince($from)[$h['id']] ?? [];
                ksort($logs);
                return ['ok' => true, 'aliskanlik' => $h, 'kayitlar' => array_values($logs),
                    'not' => 'Listede olmayan günler bildirilmedi demektir.'];
        }
        throw new UserError("Bilinmeyen araç: $name");
    }

    /** Aracın sanal ofisteki ajanı. */
    private static function agentFor(string $tool): string
    {
        return match (true) {
            in_array($tool, ['remember', 'update_memory', 'forget', 'finish_onboarding'], true) => 'hafiza',
            str_contains($tool, 'habit') => 'aliskanlik',
            default => 'planlayici',
        };
    }

    /** Kullanıcıya gösterilen etiketi ajanın ağzından cümleye çevirir. */
    public static function firstPerson(string $label): string
    {
        $map = [
            'Hafızaya eklendi: ' => 'Hafızaya ekledim: ', 'Hafıza güncellendi: ' => 'Hafızayı güncelledim: ',
            'Hafızadan silindi: ' => 'Hafızadan sildim: ', 'Plana eklendi: ' => 'Plana ekledim: ',
            'Plan güncellendi: ' => 'Planı güncelledim: ', 'Plandan silindi: ' => 'Plandan sildim: ',
            'Alışkanlık takibi başladı: ' => 'Yeni alışkanlık takibine başladım: ', 'Alışkanlık güncellendi: ' => 'Alışkanlığı güncelledim: ',
            'Takip bırakıldı: ' => 'Takibi bıraktım: ', 'Programa eklendi: ' => 'Programa ekledim: ',
            'Programa güncellendi: ' => 'Programı güncelledim: ', 'Programdan çıkarıldı: ' => 'Programdan çıkardım: ',
            'Tanışma tamamlandı' => 'Tanışmayı tamamladım',
        ];
        foreach ($map as $from => $to) {
            if (str_starts_with($label, $from)) {
                return $to . substr($label, strlen($from));
            }
        }
        return 'Kaydettim: ' . $label;
    }

    private static function pick(array $a, array $keys): array
    {
        $out = [];
        foreach ($keys as $k) {
            if (array_key_exists($k, $a)) {
                $out[$k] = $a[$k];
            }
        }
        return $out;
    }

    private static function itemLabel(array $it): string
    {
        $when = trim(($it['tarih'] ?? '') . ' ' . ($it['saat'] ?? ''));
        $status = ['acik' => '', 'tamam' => ' ✓', 'kismen' => ' (kısmen)', 'yapilmadi' => ' (yapılmadı)'][$it['durum']];
        return $it['baslik'] . ($when !== '' ? " ($when)" : '') . $status;
    }
}
