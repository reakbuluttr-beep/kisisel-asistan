<?php
declare(strict_types=1);

namespace Vexa;

use Vexa\Ai\Providers;

defined('VEXA') || exit;

final class Api
{
    public static function handle(string $action): never
    {
        try {
            if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
                json_out(['error' => 'POST gerekli'], 405);
            }
            if (!Auth::checkCsrf($_SERVER['HTTP_X_CSRF'] ?? null)) {
                json_out(['error' => 'Oturum süresi doldu, sayfayı yenile.', 'reload' => true], 403);
            }
            if ($action === 'login') {
                Auth::login((string)(self::input()['password'] ?? ''));
                json_out(['ok' => true]);
            }
            if (!Auth::check()) {
                json_out(['error' => 'Giriş gerekli', 'reload' => true], 401);
            }
            Ofis::scheduleDailySummary();
            json_out(self::dispatch($action, self::input()));
        } catch (UserError $e) {
            json_out(['error' => $e->getMessage()], 400);
        } catch (\Throwable $e) {
            error_log('Vexa: ' . $e);
            json_out(['error' => 'Sunucu hatası: ' . $e->getMessage()], 500);
        }
    }

    private static function input(): array
    {
        if (str_starts_with((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json')) {
            $d = json_decode((string)file_get_contents('php://input'), true);
            return is_array($d) ? $d : [];
        }
        return $_POST;
    }

    private static function dispatch(string $action, array $in): array
    {
        $s = static fn(string $k, string $def = ''): string => isset($in[$k]) && is_scalar($in[$k]) ? (string)$in[$k] : $def;
        $today = now()->format('Y-m-d');

        switch ($action) {
            case 'logout':
                Auth::logout();
                return ['ok' => true];

            // ----- Sohbet -----
            case 'chat.history':
                $cfg = Store::read('config');
                return [
                    'messages' => Data::messages(100),
                    'ai_count' => count(Providers::chain()),
                    'onboarding' => $cfg['onboarding'] ?? 'devam',
                ];

            case 'chat.send':
                // Mesaj önce kaydedilir; telefon bağlantıyı kesse (sekme/uygulama değişse)
                // bile sunucu cevabı üretip kaydetmeye devam eder.
                ignore_user_abort(true);
                session_write_close(); // uzun istek diğer ekranları kilitlemesin
                $debate = !empty($in['debate']);
                @set_time_limit($debate ? 400 : 300);
                $retry = !empty($in['retry']);
                if ($retry) {
                    // Son kullanıcı mesajını yeniden cevapla; önceki hata notunu kaldır.
                    $userMsg = Store::update('messages', static function (array &$all): ?array {
                        while ($all && !empty(end($all)['error'])) {
                            array_pop($all);
                        }
                        $last = end($all);
                        return ($last && $last['role'] === 'user') ? $last : null;
                    });
                    if ($userMsg === null) {
                        throw new UserError('Tekrar denenecek mesaj bulunamadı.');
                    }
                    $debate = $debate || !empty($userMsg['debate']);
                } else {
                    $text = str_limit($s('text'), 4000);
                    if ($text === '') {
                        throw new UserError('Boş mesaj gönderilemez.');
                    }
                    $userMsg = ['id' => new_id(), 'role' => 'user', 'content' => $text, 'at' => now()->format('c'), 'debate' => $debate];
                    Data::appendMessages([$userMsg]);
                }
                $history = array_values(array_map(
                    static fn($m) => ['role' => $m['role'], 'content' => $m['content']],
                    array_filter(Data::messages(21), static fn($m) => empty($m['error']))
                ));
                Ofis::busy('vexa', true);
                try {
                    $res = Providers::chat($history, $debate);
                } catch (\Throwable $e) {
                    Ofis::busy('vexa', false);
                    Ofis::log('vexa', 'Mesaja cevap veremedim: hiçbir yapay zekâ yanıt vermedi.', 'hata');
                    $errMsg = ['id' => new_id(), 'role' => 'assistant', 'error' => true, 'at' => now()->format('c'),
                        'content' => $e instanceof UserError ? $e->getMessage() : 'Sunucu hatası: ' . $e->getMessage()];
                    Data::appendMessages([$errMsg]);
                    return ['messages' => [$userMsg, $errMsg], 'failed' => true];
                }
                Ofis::busy('vexa', false);
                Ofis::log('vexa', ($debate ? 'Soruyu yapay zekâlara tartıştırdım ve cevapladım' : Context::ownerName() . ' ile konuştum')
                    . ($res['actions'] ? ', ' . count($res['actions']) . ' kayıt yaptım.' : '.'));
                $reply = $res['text'] !== '' ? $res['text'] : ($res['actions'] ? 'Tamamdır.' : '…');
                $asst = ['id' => new_id(), 'role' => 'assistant', 'content' => $reply, 'actions' => $res['actions'], 'at' => now()->format('c'),
                    'provider' => $res['provider'], 'notes' => $res['notes'], 'opinions' => $res['opinions']];
                Data::appendMessages([$asst]);
                return ['messages' => [$userMsg, $asst]];

            case 'chat.clear':
                Store::write('messages', []);
                return ['ok' => true];

            // ----- Plan -----
            case 'plan':
                $date = $s('date', $today);
                if (!valid_date($date)) {
                    $date = $today;
                }
                return [
                    'date' => $date,
                    'today' => $today,
                    'items' => Data::itemsBetween($date, $date),
                    'undated' => Data::undatedOpen(),
                    'overdue' => $date === $today ? Data::overdueOpen($today) : [],
                    'program' => Data::programFor($date),
                ];

            // ----- Haftalık program -----
            case 'program':
                return ['program' => Data::program()];

            case 'program.save':
                $fields = array_intersect_key($in, array_flip(['baslik', 'alan', 'gunler', 'saat', 'sure_dk', 'not']));
                $id = $s('id');
                $b = Data::saveBlock($fields, $id !== '' ? $id : null);
                Ofis::log('planlayici', ($id !== '' ? 'Programdaki bloğu güncelledim: ' : 'Programa ekrandan eklenen bloğu kaydettim: ') . $b['baslik']);
                return ['program' => Data::program()];

            case 'program.delete':
                Data::deleteBlock($s('id'));
                return ['program' => Data::program()];

            case 'program.mark':
                $b = Data::markBlock($s('id'), $s('date', $today), $s('durum'));
                $lbl = ['acik' => 'işaretini kaldırdım', 'tamam' => 'tamamlandı olarak işaretledim', 'kismen' => 'kısmen olarak işaretledim', 'yapilmadi' => 'yapılmadı olarak işaretledim'][$b['durum']];
                Ofis::log('planlayici', $b['baslik'] . ' bloğunu ' . $lbl . '.');
                return ['ok' => true];

            case 'item.save':
                $fields = array_intersect_key($in, array_flip(['baslik', 'tur', 'tarih', 'saat', 'sure_dk', 'not', 'durum']));
                $id = $s('id');
                $item = Data::saveItem($fields, $id !== '' ? $id : null);
                Ofis::log('planlayici', ($id !== '' ? 'Ekrandan gelen değişikliği kaydettim: ' : 'Ekrandan eklenen işi kaydettim: ') . $item['baslik']);
                return ['item' => $item];

            case 'item.delete':
                $gone = Data::deleteItem($s('id'));
                Ofis::log('planlayici', 'Ekrandan silinen işi kaldırdım: ' . $gone['baslik']);
                return ['ok' => true];

            // ----- Alışkanlıklar -----
            case 'habits':
                return self::habitsView();

            case 'habit.save':
                $fields = array_intersect_key($in, array_flip(['ad', 'tur', 'hedef', 'birim', 'aktif']));
                $id = $s('id');
                Data::saveHabit($fields, $id !== '' ? $id : null);
                return self::habitsView();

            case 'habit.log':
                $date = $s('date', $today);
                $mode = $s('mode') === 'ekle' ? 'ekle' : 'ayarla';
                $log = Data::logHabit($s('id'), $date, (float)$s('value', '0'), $mode);
                $hb = Data::findHabit($s('id'));
                Ofis::log('aliskanlik', 'Ekrandan kaydettim: ' . ($hb['ad'] ?? 'alışkanlık') . ' ' . rtrim(rtrim(number_format($log['deger'], 2, ',', ''), '0'), ','));
                return self::habitsView();

            // ----- Hafıza -----
            case 'memory':
                return ['memory' => array_reverse(Data::memory())];

            case 'memory.save':
                $id = $s('id');
                $m = Data::saveMemory($s('metin'), $s('kategori', 'genel'), $id !== '' ? $id : null);
                Ofis::log('hafiza', ($id !== '' ? 'Ekrandan düzeltilen bilgiyi güncelledim: ' : 'Ekrandan eklenen bilgiyi kaydettim: ') . $m['metin']);
                return ['memory' => array_reverse(Data::memory())];

            case 'memory.delete':
                Data::deleteMemory($s('id'));
                return ['memory' => array_reverse(Data::memory())];

            // ----- Ayarlar -----
            case 'settings':
                return self::settingsView();

            case 'settings.save':
                self::saveSettings($in);
                return self::settingsView();

            case 'ai.models':
                return ['models' => Providers::models($s('provider'))];

            case 'ai.test':
                session_write_close();
                @set_time_limit(120);
                $reply = Providers::test($s('provider'));
                return ['reply' => mb_substr($reply, 0, 200)];

            case 'ai.chain':
                $ids = array_values(array_unique(array_filter((array)($in['chain'] ?? []), 'is_string')));
                $all = Providers::all();
                foreach ($ids as $id) {
                    if (!isset($all[$id])) {
                        throw new UserError('Bilinmeyen sağlayıcı.');
                    }
                }
                Store::update('config', static function (array &$cfg) use ($ids): void {
                    $cfg['ai']['chain'] = $ids;
                });
                return self::settingsView();

            // ----- Instagram -----
            case 'instagram':
                return Instagram::view();

            case 'instagram.import':
                $f = $_FILES['file'] ?? null;
                if (!$f || ($f['error'] ?? 1) !== UPLOAD_ERR_OK) {
                    throw new UserError('Dosya yüklenemedi (kod ' . (int)($f['error'] ?? 4) . '). Dosya sunucunun yükleme sınırından büyük olabilir.');
                }
                @set_time_limit(120);
                return Instagram::import($f['tmp_name'], (string)$f['name'], !empty($in['replace']));

            case 'instagram.delete':
                return Instagram::deleteSnapshot($s('at'));

            case 'instagram.reset':
                return Instagram::reset();

            // ----- Bildirimler ve cron -----
            case 'push.key':
                return ['public' => Push::vapid()['public']];

            case 'push.subscribe':
                $count = Push::subscribe((array)($in['sub'] ?? []), (string)($_SERVER['HTTP_USER_AGENT'] ?? ''), $s('app_url'));
                return ['devices' => $count];

            case 'push.unsubscribe':
                return ['devices' => Push::unsubscribe($s('endpoint'))];

            case 'push.test':
                @set_time_limit(60);
                $r = Push::sendAll('Vexa test bildirimi', 'Bildirimler çalışıyor ' . Context::ownerName() . ' 🎉', './?tab=settings', 'test');
                if ($r['sent'] === 0 && !$r['errors'] && !$r['removed']) {
                    throw new UserError('Bildirim açık bir cihaz yok. Önce "Bu cihazda bildirimleri aç"a bas.');
                }
                Ofis::log('hatirlatici', $r['sent'] > 0 ? "Test bildirimi gönderdim ({$r['sent']} cihaz)." : 'Test bildirimini gönderemedim.', $r['sent'] > 0 ? 'ok' : 'hata');
                return $r;

            case 'notify.save':
                Cron::saveSettings((int)$s('once_dk', '10'), $s('aksam'));
                return self::settingsView();

            case 'cron.regen':
                Cron::regenerate();
                return self::settingsView();

            // ----- Sanal Ofis -----
            case 'ofis.key.save':
                Ofis::saveKey($s('key'));
                return self::settingsView();

            case 'ofis.key.delete':
                Ofis::deleteKey();
                return self::settingsView();

            case 'onboarding.restart':
                Store::update('config', static function (array &$cfg): void {
                    $cfg['onboarding'] = 'devam';
                });
                return ['ok' => true];

            case 'password.change':
                Auth::changePassword($s('current'), $s('new'));
                return ['ok' => true];

            case 'update.upload':
                $f = $_FILES['file'] ?? null;
                if (!$f || ($f['error'] ?? 1) !== UPLOAD_ERR_OK) {
                    $err = (int)($f['error'] ?? 4);
                    throw new UserError(match ($err) {
                        UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'Dosya sunucunun yükleme sınırından büyük.',
                        UPLOAD_ERR_NO_FILE => 'Dosya seçilmedi.',
                        default => "Dosya yüklenemedi (kod $err).",
                    });
                }
                @set_time_limit(300);
                return Updater::apply($f['tmp_name'], $s('password'));

            case 'update.rollback':
                @set_time_limit(300);
                return Updater::rollback($s('password'));
        }
        throw new UserError('Bilinmeyen işlem.');
    }

    private static function habitsView(): array
    {
        $now = now();
        $from = $now->modify('-6 days')->format('Y-m-d');
        $logs = Data::habitLogsSince($from);
        $out = [];
        foreach (Data::habits() as $h) {
            $days = [];
            for ($i = 6; $i >= 0; $i--) {
                $d = $now->modify("-$i days")->format('Y-m-d');
                $days[] = ['date' => $d, 'value' => $logs[$h['id']][$d]['deger'] ?? null];
            }
            $h['days'] = $days;
            $h['today'] = $days[6]['value'];
            $out[] = $h;
        }
        return ['habits' => $out, 'today' => $now->format('Y-m-d')];
    }

    private static function settingsView(): array
    {
        $cfg = Store::read('config');
        $ai = $cfg['ai'] ?? [];
        $providers = [];
        foreach (Providers::all() as $id => $p) {
            $providers[] = [
                'id' => $id,
                'ad' => $p['ad'],
                'anahtar_adresi' => $p['anahtar_adresi'],
                'key_set' => !empty($ai['keys'][$id]),
                'model' => (string)(($ai['models'][$id] ?? '') ?: $p['model']),
            ];
        }
        return [
            'owner_name' => $cfg['owner_name'] ?? 'Sahip',
            'timezone' => $cfg['timezone'] ?? 'Europe/Istanbul',
            'timezones' => \DateTimeZone::listIdentifiers(),
            'chain' => array_values($ai['chain'] ?? []),
            'custom_base' => $ai['custom_base'] ?? '',
            'providers' => $providers,
            'version' => VEXA_VERSION,
            'zip' => class_exists(\ZipArchive::class),
            'backups' => count(Updater::backups()),
            'upload_limit' => ini_get('upload_max_filesize'),
            'ofis' => ['key_set' => Ofis::hasKey(), 'url' => Ofis::statusUrl()],
            'push' => ['supported' => Push::supported(), 'devices' => Push::devices()],
            'bildirim' => Cron::settings(),
            'leads' => Cron::LEADS,
            'cron' => Cron::status() + ['url' => Cron::url()],
        ];
    }

    private static function saveSettings(array $in): void
    {
        Store::update('config', static function (array &$cfg) use ($in): void {
            if (isset($in['owner_name'])) {
                $name = str_limit((string)$in['owner_name'], 40);
                $cfg['owner_name'] = $name !== '' ? $name : 'Sahip';
            }
            if (isset($in['timezone'])) {
                if (!in_array($in['timezone'], \DateTimeZone::listIdentifiers(), true)) {
                    throw new UserError('Geçersiz saat dilimi.');
                }
                $cfg['timezone'] = $in['timezone'];
            }
            $all = Providers::all();
            if (isset($in['provider'])) {
                if (!isset($all[$in['provider']])) {
                    throw new UserError('Bilinmeyen sağlayıcı.');
                }
                $id = $in['provider'];
                if (isset($in['model'])) {
                    $cfg['ai']['models'][$id] = str_limit((string)$in['model'], 200);
                }
                if (isset($in['key']) && trim((string)$in['key']) !== '') {
                    $cfg['ai']['keys'][$id] = trim((string)$in['key']);
                }
                if (!empty($in['key_delete'])) {
                    unset($cfg['ai']['keys'][$id]);
                    $cfg['ai']['chain'] = array_values(array_diff($cfg['ai']['chain'] ?? [], [$id]));
                }
                if ($id === 'custom' && isset($in['custom_base'])) {
                    $base = trim((string)$in['custom_base']);
                    if ($base !== '' && !preg_match('#^https?://#i', $base)) {
                        throw new UserError('Özel adres http:// veya https:// ile başlamalı.');
                    }
                    $cfg['ai']['custom_base'] = rtrim($base, '/');
                }
                // Anahtarı olan sağlayıcı kaydedilince yedek listesinin sonuna eklenir.
                if (!empty($in['use']) && !empty($cfg['ai']['keys'][$id]) && !in_array($id, $cfg['ai']['chain'] ?? [], true)) {
                    $cfg['ai']['chain'][] = $id;
                }
            }
        });
    }
}
