<?php
declare(strict_types=1);

namespace Vexa;

defined('VEXA') || exit;

/**
 * Instagram'ın "Bilgilerini indir" dosyasından takipçi analizi.
 * Instagram'a bağlanılmaz, şifre istenmez: kullanıcının kendi indirdiği
 * dosya okunur ve bir önceki yüklemeyle karşılaştırılır.
 */
final class Instagram
{
    private const KEEP_SNAPSHOTS = 12;
    private const MAX_FILE_BYTES = 200 * 1024 * 1024;

    /** Yüklenen .zip ya da .json dosyasını içe aktarır. */
    public static function import(string $path, string $originalName, bool $replaceOld = false): array
    {
        if (!is_file($path) || filesize($path) > self::MAX_FILE_BYTES) {
            throw new UserError('Dosya yüklenemedi ya da çok büyük (en fazla 200 MB). Instagram\'dan sadece "Takipçiler ve takip edilenler" verisini iste.');
        }
        $files = [];
        if (preg_match('/\.zip$/i', $originalName)) {
            if (!class_exists(\ZipArchive::class)) {
                throw new UserError('Sunucuda zip eklentisi kapalı. Zip içindeki .json dosyalarını tek tek yükleyebilirsin.');
            }
            $zip = new \ZipArchive();
            if ($zip->open($path) !== true) {
                throw new UserError('Zip dosyası açılamadı.');
            }
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string)$zip->getNameIndex($i);
                if (preg_match('#(followers_and_following|connections)/.*\.json$#i', $name) || preg_match('#(^|/)(followers(_\d+)?|following|pending_follow_requests|recently_unfollowed_\w+|follow_requests_you\W?ve_received)\.json$#i', $name)) {
                    $content = $zip->getFromIndex($i);
                    if ($content !== false && strlen($content) < 50 * 1024 * 1024) {
                        $files[basename($name)] = $content;
                    }
                }
            }
            $zip->close();
        } elseif (preg_match('/\.json$/i', $originalName)) {
            $files[basename($originalName)] = (string)file_get_contents($path);
        } else {
            throw new UserError('Instagram\'dan indirdiğin .zip dosyasını ya da içindeki .json dosyasını seç.');
        }

        $found = ['followers' => [], 'following' => [], 'pending' => [], 'received' => [], 'unfollowed_by_me' => []];
        $seen = [];
        $diag = [];
        foreach ($files as $name => $content) {
            $data = json_decode($content, true);
            if (!is_array($data)) {
                continue;
            }
            $kind = self::kindOf($name, $data);
            if ($kind === null) {
                continue;
            }
            $seen[$kind] = true;
            [$names, $st] = self::usernames($data);
            foreach ($names as $u) {
                $found[$kind][$u] = true;
            }
            $d = $diag[$kind] ?? ['dosyalar' => [], 'kayit' => 0, 'atlanan' => 0, 'en_eski' => null, 'en_yeni' => null];
            $d['dosyalar'][] = $name;
            $d['kayit'] += $st['kayit'];
            $d['atlanan'] += $st['atlanan'];
            foreach (['en_eski' => 'min', 'en_yeni' => 'max'] as $k => $fn) {
                if ($st[$k] !== null) {
                    $d[$k] = $d[$k] === null ? $st[$k] : $fn($d[$k], $st[$k]);
                }
            }
            $diag[$kind] = $d;
        }
        if (!isset($seen['followers']) && !isset($seen['following'])) {
            throw new UserError('Dosyada takipçi ya da takip listesi bulunamadı. Instagram\'dan "Takipçiler ve takip edilenler" verisini JSON biçiminde indirdiğinden emin ol.');
        }

        $snap = ['at' => now()->format('c')];
        foreach ($found as $k => $set) {
            $list = array_keys($set);
            sort($list);
            $snap[$k] = $list;
        }

        if ($replaceOld) {
            Store::write('instagram', ['snapshots' => [], 'last_diff' => null]);
        }
        // Tek dosya yüklendiyse eksik listeyi bir önceki yüklemeden tamamla.
        $store = Store::read('instagram', ['snapshots' => []]);
        $prev = $store['snapshots'] ? end($store['snapshots']) : null;
        foreach (['followers', 'following'] as $k) {
            if (!isset($seen[$k]) && $prev) {
                $snap[$k] = $prev[$k];
            }
        }
        $snap['partial'] = !(isset($seen['followers']) && isset($seen['following']));
        $snap['diag'] = $diag;

        $diff = null;
        if ($prev) {
            $diff = [
                'since' => $prev['at'],
                'lost' => count(array_diff($prev['followers'], $snap['followers'])),
                'gained' => count(array_diff($snap['followers'], $prev['followers'])),
            ];
        }
        Store::update('instagram', static function (array &$s) use ($snap, $diff): void {
            $s['snapshots'] ??= [];
            $s['snapshots'][] = $snap;
            $s['snapshots'] = array_slice($s['snapshots'], -self::KEEP_SNAPSHOTS);
            $s['last_diff'] = $diff;
        }, ['snapshots' => []]);

        $msg = 'Yeni Instagram verisini yükledim: ' . count($snap['followers']) . ' takipçi, ' . count($snap['following']) . ' takip.';
        if ($diff) {
            $msg .= " Önceki veriden beri {$diff['lost']} kişi bıraktı, {$diff['gained']} kişi geldi.";
        }
        Ofis::log('instagram', $msg);
        return self::view();
    }

    /** Dosyanın hangi liste olduğunu adından ya da içeriğinden anlar. */
    private static function kindOf(string $name, array $data): ?string
    {
        $n = strtolower($name);
        return match (true) {
            str_starts_with($n, 'followers') => 'followers',
            $n === 'following.json' || isset($data['relationships_following']) => 'following',
            str_starts_with($n, 'pending_follow_requests') || isset($data['relationships_follow_requests_sent']) => 'pending',
            str_contains($n, 'received') || isset($data['relationships_follow_requests_received']) => 'received',
            str_starts_with($n, 'recently_unfollowed') || isset($data['relationships_unfollowed_users']) => 'unfollowed_by_me',
            default => null,
        };
    }

    /**
     * Instagram'ın JSON biçimlerinden kullanıcı adlarını çıkarır (eski ve yeni biçim).
     * Öncelik: value alanı, sonra profil adresi, en son başlık (başlık bazen görünen isimdir).
     * @return array{0:string[],1:array{kayit:int,atlanan:int,en_eski:?int,en_yeni:?int}}
     */
    private static function usernames(array $data): array
    {
        // Liste ya doğrudan dizi ya da tek anahtarlı bir nesnenin içinde.
        $list = array_is_list($data) ? $data : (count($data) === 1 ? reset($data) : []);
        $stats = ['kayit' => 0, 'atlanan' => 0, 'en_eski' => null, 'en_yeni' => null];
        if (!is_array($list)) {
            return [[], $stats];
        }
        $out = [];
        $valid = static fn($u): bool => is_string($u) && preg_match('/^[A-Za-z0-9._]{1,30}$/', $u) === 1;
        foreach ($list as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $stats['kayit']++;
            $sld = $entry['string_list_data'][0] ?? [];
            $u = $sld['value'] ?? null;
            if (!$valid($u) && isset($sld['href']) && preg_match('#instagram\.com/(?:_u/)?([A-Za-z0-9._]+)#', (string)$sld['href'], $m)) {
                $u = $m[1];
            }
            if (!$valid($u)) {
                $u = $entry['title'] ?? null;
            }
            if (!$valid($u)) {
                $stats['atlanan']++;
                continue;
            }
            $out[] = strtolower($u);
            $ts = isset($sld['timestamp']) && is_numeric($sld['timestamp']) ? (int)$sld['timestamp'] : null;
            if ($ts) {
                $stats['en_eski'] = $stats['en_eski'] === null ? $ts : min($stats['en_eski'], $ts);
                $stats['en_yeni'] = $stats['en_yeni'] === null ? $ts : max($stats['en_yeni'], $ts);
            }
        }
        return [$out, $stats];
    }

    /** Bir yüklemeyi siler ($at: yüklemenin zamanı). Karşılaştırma kalanlara göre yeniden yapılır. */
    public static function deleteSnapshot(string $at): array
    {
        Store::update('instagram', static function (array &$s) use ($at): void {
            $before = count($s['snapshots'] ?? []);
            $s['snapshots'] = array_values(array_filter($s['snapshots'] ?? [], static fn($x) => $x['at'] !== $at));
            if (count($s['snapshots']) === $before) {
                throw new UserError('Yükleme bulunamadı.');
            }
            $s['last_diff'] = self::diffOf($s['snapshots']);
        }, ['snapshots' => []]);
        Ofis::log('instagram', 'Eski bir Instagram yüklemesini sildim.');
        return self::view();
    }

    /** Bütün yüklemeleri siler. */
    public static function reset(): array
    {
        Store::write('instagram', ['snapshots' => [], 'last_diff' => null]);
        Ofis::log('instagram', 'Bütün Instagram yüklemelerini sildim, baştan başlıyorum.');
        return self::view();
    }

    private static function diffOf(array $snaps): ?array
    {
        $n = count($snaps);
        if ($n < 2) {
            return null;
        }
        [$prev, $cur] = [$snaps[$n - 2], $snaps[$n - 1]];
        return ['since' => $prev['at'], 'lost' => count(array_diff($prev['followers'], $cur['followers'])),
            'gained' => count(array_diff($cur['followers'], $prev['followers']))];
    }

    /** Ekranda gösterilecek karşılaştırma. */
    public static function view(): array
    {
        $store = Store::read('instagram', ['snapshots' => []]);
        $snaps = $store['snapshots'] ?? [];
        if (!$snaps) {
            return ['has' => false, 'uploads' => []];
        }
        $cur = end($snaps);
        $prev = count($snaps) > 1 ? $snaps[count($snaps) - 2] : null;
        $followers = $cur['followers'];
        $following = $cur['following'];
        return [
            'has' => true,
            'at' => $cur['at'],
            'prev_at' => $prev['at'] ?? null,
            'partial' => $cur['partial'] ?? false,
            'diag' => $cur['diag'] ?? null,
            'uploads' => array_reverse(array_map(static fn($x) => [
                'at' => $x['at'], 'followers' => count($x['followers']), 'following' => count($x['following']),
                'partial' => $x['partial'] ?? false,
            ], $snaps)),
            'counts' => ['followers' => count($followers), 'following' => count($following)],
            'lists' => [
                'lost' => $prev ? array_values(array_diff($prev['followers'], $followers)) : null,
                'gained' => $prev ? array_values(array_diff($followers, $prev['followers'])) : null,
                'not_back' => array_values(array_diff($following, $followers)),
                'fans' => array_values(array_diff($followers, $following)),
                'pending' => $cur['pending'],
                'received' => $cur['received'],
            ],
        ];
    }

    /** Vexa'nın sohbette bilmesi için kısa özet. */
    public static function contextLine(): ?string
    {
        $v = self::view();
        if (!$v['has']) {
            return null;
        }
        $L = 'Son Instagram verisi (' . substr($v['at'], 0, 10) . '): ' . $v['counts']['followers'] . ' takipçi, '
            . $v['counts']['following'] . ' takip, geri takip etmeyen ' . count($v['lists']['not_back']) . ' kişi.';
        if ($v['lists']['lost'] !== null) {
            $L .= ' Önceki veriden (' . substr((string)$v['prev_at'], 0, 10) . ') beri bırakan ' . count($v['lists']['lost'])
                . ', yeni gelen ' . count($v['lists']['gained']) . ' kişi.';
        }
        return $L;
    }
}
