<?php
declare(strict_types=1);

namespace Vexa;

use Vexa\Ai\Http;

defined('VEXA') || exit;

/**
 * Web Push (RFC 8030/8291/8292): telefona bildirim. Kütüphanesiz, OpenSSL ile.
 * - VAPID anahtarı ilk kullanımda üretilir ve config'te saklanır.
 * - Abonelikler (cihazlar) data/push_subs dosyasında tutulur.
 */
final class Push
{
    private const P256_SPKI_PREFIX = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

    // ---------- Base64url ----------

    public static function b64u(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    public static function unb64u(string $s): string
    {
        $s = strtr($s, '-_', '+/');
        return (string)base64_decode($s . str_repeat('=', (4 - strlen($s) % 4) % 4), true);
    }

    // ---------- VAPID anahtarı ----------

    /** @return array{public:string, pem:string} public: base64url 65 bayt nokta */
    public static function vapid(): array
    {
        $cfg = Store::read('config');
        if (!empty($cfg['push']['vapid_pem']) && !empty($cfg['push']['vapid_public'])) {
            return ['public' => $cfg['push']['vapid_public'], 'pem' => $cfg['push']['vapid_pem']];
        }
        self::requireCrypto();
        [$pem, $point] = self::newKey();
        Store::update('config', static function (array &$c) use ($pem, $point): void {
            if (empty($c['push']['vapid_pem'])) {
                $c['push']['vapid_pem'] = $pem;
                $c['push']['vapid_public'] = self::b64u($point);
            }
        });
        return self::vapid();
    }

    public static function supported(): bool
    {
        return function_exists('openssl_pkey_new') && function_exists('openssl_pkey_derive') && function_exists('hash_hkdf')
            && in_array('aes-128-gcm', openssl_get_cipher_methods(), true);
    }

    private static function requireCrypto(): void
    {
        if (!self::supported()) {
            throw new UserError('Sunucudaki PHP OpenSSL eklentisi bildirim şifrelemesini desteklemiyor.');
        }
    }

    /** @return array{0:string,1:string} [özel anahtar PEM, 65 baytlık açık nokta] */
    private static function newKey(): array
    {
        $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        if ($key === false) {
            throw new UserError('Bildirim anahtarı üretilemedi (OpenSSL).');
        }
        openssl_pkey_export($key, $pem);
        $d = openssl_pkey_get_details($key)['ec'];
        $point = "\x04" . str_pad($d['x'], 32, "\0", STR_PAD_LEFT) . str_pad($d['y'], 32, "\0", STR_PAD_LEFT);
        return [$pem, $point];
    }

    // ---------- Abonelikler ----------

    public static function subscribe(array $sub, string $ua, string $appUrl): int
    {
        $endpoint = (string)($sub['endpoint'] ?? '');
        $p256 = (string)($sub['keys']['p256dh'] ?? '');
        $auth = (string)($sub['keys']['auth'] ?? '');
        if (!preg_match('#^https://#', $endpoint) || strlen(self::unb64u($p256)) !== 65 || strlen(self::unb64u($auth)) !== 16) {
            throw new UserError('Tarayıcıdan geçersiz bildirim aboneliği geldi.');
        }
        Store::update('config', static function (array &$c) use ($appUrl): void {
            if (preg_match('#^https://#', $appUrl)) {
                $c['push']['app_url'] = $appUrl;
            }
        });
        return Store::update('push_subs', static function (array &$subs) use ($endpoint, $p256, $auth, $ua): int {
            $subs = array_values(array_filter($subs, static fn($s) => $s['endpoint'] !== $endpoint));
            $subs[] = ['endpoint' => $endpoint, 'p256dh' => $p256, 'auth' => $auth, 'cihaz' => self::deviceName($ua), 'at' => now()->format('c')];
            return count($subs);
        });
    }

    public static function unsubscribe(string $endpoint): int
    {
        return Store::update('push_subs', static function (array &$subs) use ($endpoint): int {
            $subs = array_values(array_filter($subs, static fn($s) => $s['endpoint'] !== $endpoint));
            return count($subs);
        });
    }

    public static function devices(): array
    {
        return array_map(static fn($s) => ['cihaz' => $s['cihaz'], 'at' => $s['at'], 'endpoint' => $s['endpoint']], Store::read('push_subs'));
    }

    private static function deviceName(string $ua): string
    {
        return match (true) {
            str_contains($ua, 'iPhone') => 'iPhone',
            str_contains($ua, 'iPad') => 'iPad',
            str_contains($ua, 'Android') => 'Android',
            str_contains($ua, 'Mac') => 'Mac',
            str_contains($ua, 'Windows') => 'Windows',
            default => 'Cihaz',
        };
    }

    // ---------- Gönderme ----------

    /**
     * Bütün cihazlara bildirim gönderir. Süresi dolmuş abonelikler silinir.
     * @return array{sent:int, failed:int, removed:int, errors:string[]}
     */
    public static function sendAll(string $title, string $body, string $url = './', string $tag = 'vexa'): array
    {
        $subs = Store::read('push_subs');
        $res = ['sent' => 0, 'failed' => 0, 'removed' => 0, 'errors' => []];
        if (!$subs) {
            return $res;
        }
        self::requireCrypto();
        $payload = json_encode(['title' => $title, 'body' => $body, 'url' => $url, 'tag' => $tag], JSON_UNESCAPED_UNICODE);
        $dead = [];
        foreach ($subs as $s) {
            try {
                [$code, $resp] = self::sendOne($s, (string)$payload);
                if ($code >= 200 && $code < 300) {
                    $res['sent']++;
                } elseif ($code === 404 || $code === 410) {
                    $dead[] = $s['endpoint'];
                    $res['removed']++;
                } else {
                    $res['failed']++;
                    $res['errors'][] = $s['cihaz'] . ': ' . Http::errorMessage($code, $resp);
                }
            } catch (\Throwable $e) {
                $res['failed']++;
                $res['errors'][] = $s['cihaz'] . ': ' . $e->getMessage();
            }
        }
        if ($dead) {
            Store::update('push_subs', static function (array &$all) use ($dead): void {
                $all = array_values(array_filter($all, static fn($s) => !in_array($s['endpoint'], $dead, true)));
            });
        }
        return $res;
    }

    /** @return array{0:int,1:mixed} */
    private static function sendOne(array $sub, string $payload): array
    {
        $body = self::encrypt($payload, self::unb64u($sub['p256dh']), self::unb64u($sub['auth']));
        $parts = parse_url($sub['endpoint']);
        $aud = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        $v = self::vapid();
        $jwt = self::jwt($aud, $v['pem']);
        $ch = curl_init($sub['endpoint']);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/octet-stream',
                'Content-Encoding: aes128gcm',
                'TTL: 3600',
                'Urgency: high',
                'Authorization: vapid t=' . $jwt . ', k=' . $v['public'],
            ],
        ]);
        $raw = curl_exec($ch);
        if ($raw === false) {
            $err = curl_error($ch);
            curl_close($ch);
            throw new UserError('Bildirim sunucusuna ulaşılamadı: ' . $err);
        }
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return [$code, json_decode($raw, true) ?? $raw];
    }

    /** VAPID JWT (ES256). */
    public static function jwt(string $aud, string $pem): string
    {
        $cfg = Store::read('config');
        $sub = (string)($cfg['push']['app_url'] ?? '');
        if (!preg_match('#^https://#', $sub)) {
            $sub = 'mailto:vexa@localhost';
        }
        $h = self::b64u('{"typ":"JWT","alg":"ES256"}');
        $c = self::b64u((string)json_encode(['aud' => $aud, 'exp' => time() + 12 * 3600, 'sub' => $sub], JSON_UNESCAPED_SLASHES));
        $key = openssl_pkey_get_private($pem);
        if ($key === false || !openssl_sign("$h.$c", $der, $key, OPENSSL_ALGO_SHA256)) {
            throw new UserError('Bildirim imzası oluşturulamadı.');
        }
        return "$h.$c." . self::b64u(self::derToRaw($der));
    }

    /** ECDSA imzasını DER biçiminden 64 baytlık r||s biçimine çevirir. */
    private static function derToRaw(string $der): string
    {
        $pos = 2; // 0x30 len
        if (ord($der[1]) & 0x80) {
            $pos += ord($der[1]) & 0x7f;
        }
        $out = '';
        for ($i = 0; $i < 2; $i++) {
            $pos++; // 0x02
            $len = ord($der[$pos++]);
            $int = substr($der, $pos, $len);
            $pos += $len;
            $out .= str_pad(ltrim($int, "\0"), 32, "\0", STR_PAD_LEFT);
        }
        return $out;
    }

    /** RFC 8291 aes128gcm şifreleme. */
    public static function encrypt(string $payload, string $uaPublic, string $authSecret): string
    {
        [$asPem, $asPublic] = self::newKey();
        $asPriv = openssl_pkey_get_private($asPem);
        $uaPem = "-----BEGIN PUBLIC KEY-----\n"
            . chunk_split(base64_encode(hex2bin(self::P256_SPKI_PREFIX) . $uaPublic), 64, "\n")
            . "-----END PUBLIC KEY-----\n";
        $uaKey = openssl_pkey_get_public($uaPem);
        if ($uaKey === false || $asPriv === false) {
            throw new UserError('Cihazın bildirim anahtarı okunamadı.');
        }
        $shared = openssl_pkey_derive($uaKey, $asPriv, 32);
        if ($shared === false) {
            throw new UserError('Bildirim şifrelemesi başarısız (ECDH).');
        }
        $shared = str_pad($shared, 32, "\0", STR_PAD_LEFT);
        $ikm = hash_hkdf('sha256', $shared, 32, "WebPush: info\0" . $uaPublic . $asPublic, $authSecret);
        $salt = random_bytes(16);
        $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
        $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);
        $tag = '';
        $cipher = openssl_encrypt($payload . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag);
        if ($cipher === false) {
            throw new UserError('Bildirim şifrelemesi başarısız (AES).');
        }
        return $salt . pack('N', 4096) . chr(65) . $asPublic . $cipher . $tag;
    }
}
