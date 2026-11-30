<?php
declare(strict_types=1);

namespace Vexa;

defined('VEXA') || exit;

/**
 * Zamanlanmış işler. Sunucunun cron'u cron.php'yi 5 dakikada bir çağırır:
 * - Saatli plan işleri ve program blokları için bildirim
 * - Akşam "günü kapatalım" kontrolü
 * - Sanal Ofis günlük özeti (günde en fazla bir kez)
 */
final class Cron
{
    public const LEADS = [0, 5, 10, 15, 30, 60];

    public static function token(): string
    {
        $cfg = Store::read('config');
        if (!empty($cfg['cron']['token'])) {
            return $cfg['cron']['token'];
        }
        return self::regenerate();
    }

    public static function regenerate(): string
    {
        $t = bin2hex(random_bytes(16));
        Store::update('config', static function (array &$c) use ($t): void {
            $c['cron']['token'] = $t;
        });
        return $t;
    }

    public static function url(): string
    {
        $host = (string)($_SERVER['HTTP_HOST'] ?? 'alan-adin');
        return (is_https() ? 'https' : 'http') . '://' . $host . base_path() . 'cron.php?anahtar=' . self::token();
    }

    public static function settings(): array
    {
        $cfg = Store::read('config');
        return [
            'once_dk' => (int)($cfg['bildirim']['once_dk'] ?? 10),
            'aksam' => (string)($cfg['bildirim']['aksam'] ?? '21:30'),
        ];
    }

    public static function saveSettings(int $lead, string $evening): void
    {
        if (!in_array($lead, self::LEADS, true)) {
            throw new UserError('Geçersiz hatırlatma süresi.');
        }
        if ($evening !== '' && !valid_time($evening)) {
            throw new UserError('Akşam kontrolü saati SS:DD biçiminde olmalı.');
        }
        Store::update('config', static function (array &$c) use ($lead, $evening): void {
            $c['bildirim'] = ['once_dk' => $lead, 'aksam' => $evening];
        });
    }

    public static function status(): array
    {
        $s = Store::read('cron_durum');
        return [
            'last_run' => $s['last_run'] ?? null,
            'last_source' => $s['last_source'] ?? null,
            'last_result' => $s['last_result'] ?? null,
            'last_url_run' => $s['last_url_run'] ?? null,
        ];
    }

    /** Bütün işleri bir kez çalıştırır. $source: url, cli, test */
    public static function run(string $source): array
    {
        $lock = fopen(VEXA_DATA . '/.lock_cron_run', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            return ['ok' => true, 'zaman' => now()->format('Y-m-d H:i:s'), 'not' => 'Önceki çalışma hâlâ sürüyor, atlandı.'];
        }
        try {
            @set_time_limit(120);
            $out = ['ok' => true, 'zaman' => now()->format('Y-m-d H:i:s'), 'cihaz' => count(Store::read('push_subs')),
                'hatirlatma' => [], 'aksam' => null, 'ozet' => null, 'hatalar' => []];
            try {
                $out['hatirlatma'] = self::reminders();
            } catch (\Throwable $e) {
                $out['hatalar'][] = 'Hatırlatma: ' . $e->getMessage();
            }
            try {
                $out['aksam'] = self::evening();
            } catch (\Throwable $e) {
                $out['hatalar'][] = 'Akşam kontrolü: ' . $e->getMessage();
            }
            try {
                $out['ozet'] = Ofis::dailySummaryNow() ? 'üretildi' : null;
            } catch (\Throwable $e) {
                $out['hatalar'][] = 'Günlük özet: ' . $e->getMessage();
            }
            $summary = count($out['hatirlatma']) . ' hatırlatma' . ($out['aksam'] ? ', akşam kontrolü' : '')
                . ($out['hatalar'] ? ', ' . count($out['hatalar']) . ' hata' : '');
            Store::update('cron_durum', static function (array &$s) use ($source, $summary): void {
                $s['last_run'] = now()->format('c');
                $s['last_source'] = $source;
                $s['last_result'] = $summary;
                if ($source !== 'test') {
                    $s['last_url_run'] = now()->format('c');
                }
            });
            return $out;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** Zamanı gelen saatli işler için bildirim. */
    private static function reminders(): array
    {
        if (!Store::read('push_subs')) {
            return [];
        }
        $now = now();
        $today = $now->format('Y-m-d');
        $lead = self::settings()['once_dk'];
        $sent = Store::read('push_sent');
        $due = [];
        $candidates = [];
        foreach (Data::itemsBetween($today, $today) as $i) {
            $candidates[] = ['key' => 'i_' . $i['id'] . '_' . $today, 'x' => $i, 'program' => false];
        }
        foreach (Data::programFor($today) as $b) {
            $candidates[] = ['key' => 'p_' . $b['id'] . '_' . $today, 'x' => $b, 'program' => true];
        }
        foreach ($candidates as $c) {
            $x = $c['x'];
            if ($x['durum'] !== 'acik' || empty($x['saat']) || isset($sent[$c['key']])) {
                continue;
            }
            $at = new \DateTimeImmutable($today . ' ' . $x['saat']);
            $from = $at->modify("-$lead minutes");
            // Cron gecikirse 20 dakikaya kadar yine gönder; daha geç olanı atla.
            if ($now < $from || $now > $at->modify('+20 minutes')) {
                continue;
            }
            $mins = (int)ceil(($at->getTimestamp() - $now->getTimestamp()) / 60);
            $body = $mins > 0 ? "$mins dakika sonra" : 'Zamanı geldi';
            if ($c['program']) {
                $body .= ' · Programındaki ' . $x['alan'] . ' bloğu' . ($x['sure_dk'] ? " ({$x['sure_dk']} dk)" : '');
            } elseif (($x['not'] ?? '') !== '') {
                $body .= ' · ' . $x['not'];
            }
            $r = Push::sendAll('⏰ ' . $x['saat'] . ' · ' . $x['baslik'], $body, './?tab=plan', $c['key']);
            $due[] = ['baslik' => $x['baslik'], 'saat' => $x['saat'], 'gonderilen' => $r['sent'], 'hata' => $r['errors']];
            $sent[$c['key']] = $today;
            if ($r['sent'] > 0) {
                Ofis::log('hatirlatici', "{$x['baslik']} ({$x['saat']}) için telefona hatırlatma gönderdim.");
            } else {
                Ofis::log('hatirlatici', "{$x['baslik']} ({$x['saat']}) için hatırlatma gönderemedim.", 'hata');
            }
        }
        if ($due) {
            self::saveSent($sent);
        }
        return $due;
    }

    /** Akşam: sonucu bilinmeyen işler varsa "günü kapatalım" bildirimi. */
    private static function evening(): ?string
    {
        $time = self::settings()['aksam'];
        if ($time === '' || !Store::read('push_subs')) {
            return null;
        }
        $now = now();
        $today = $now->format('Y-m-d');
        $key = 'aksam_' . $today;
        $sent = Store::read('push_sent');
        if (isset($sent[$key]) || $now->format('H:i') < $time) {
            return null;
        }
        $sent[$key] = $today;
        self::saveSent($sent);
        $open = count(array_filter(Data::itemsBetween($today, $today), static fn($x) => $x['durum'] === 'acik'))
            + count(array_filter(Data::programFor($today), static fn($x) => $x['durum'] === 'acik'));
        if ($open === 0) {
            return 'gerek yok (açık iş yok)';
        }
        $r = Push::sendAll('Günü kapatalım mı, ' . Context::ownerName() . '?',
            "Bugün $open işin sonucu bildirilmedi. Vexa'ya anlat, birlikte kapatalım.", './?tab=chat', 'aksam');
        Ofis::log('hatirlatici', $r['sent'] > 0
            ? "Akşam kontrolü için bildirim gönderdim: sonucu bilinmeyen $open iş var."
            : 'Akşam kontrolü bildirimini gönderemedim.', $r['sent'] > 0 ? 'ok' : 'hata');
        return $r['sent'] > 0 ? "gönderildi ($open açık iş)" : 'gönderilemedi';
    }

    private static function saveSent(array $sent): void
    {
        $cut = now()->modify('-3 days')->format('Y-m-d');
        Store::write('push_sent', array_filter($sent, static fn($d) => $d >= $cut));
    }

    /** Sıradaki hatırlatma (ofis ve ayarlar için). */
    public static function nextReminder(): ?string
    {
        $now = now();
        $today = $now->format('Y-m-d');
        $hm = $now->format('H:i');
        $next = null;
        foreach (array_merge(Data::itemsBetween($today, $today), Data::programFor($today)) as $x) {
            if ($x['durum'] === 'acik' && !empty($x['saat']) && $x['saat'] > $hm && ($next === null || $x['saat'] < $next['saat'])) {
                $next = $x;
            }
        }
        return $next ? "{$next['saat']} {$next['baslik']}" : null;
    }
}
