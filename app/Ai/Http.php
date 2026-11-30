<?php
declare(strict_types=1);

namespace Vexa\Ai;

use Vexa\UserError;

defined('VEXA') || exit;

final class Http
{
    public const CHAT_TIMEOUT = 90;

    /** @return array{0:int,1:mixed} [HTTP kodu, çözülmüş JSON veya ham metin] */
    public static function post(string $url, array $headers, array $body, int $timeout = self::CHAT_TIMEOUT): array
    {
        $ch = self::handle('POST', $url, array_merge(['Content-Type: application/json'], $headers), self::encode($body), $timeout);
        return self::finish($ch, curl_exec($ch));
    }

    public static function get(string $url, array $headers, int $timeout = 30): array
    {
        $ch = self::handle('GET', $url, $headers, null, $timeout);
        return self::finish($ch, curl_exec($ch));
    }

    /**
     * Birden fazla POST isteğini aynı anda gönderir (tartışma modu).
     * @param array<int, array{0:string,1:array,2:array}> $requests [url, headers, body]
     * @return array<int, array{0:int,1:mixed}|UserError> sıra korunur; hata olanlar UserError
     */
    public static function multiPost(array $requests, int $timeout = self::CHAT_TIMEOUT): array
    {
        $mh = curl_multi_init();
        $handles = [];
        foreach ($requests as $k => [$url, $headers, $body]) {
            $ch = self::handle('POST', $url, array_merge(['Content-Type: application/json'], $headers), self::encode($body), $timeout);
            curl_multi_add_handle($mh, $ch);
            $handles[$k] = $ch;
        }
        do {
            $status = curl_multi_exec($mh, $running);
            if ($running) {
                curl_multi_select($mh, 1.0);
            }
        } while ($running && $status === CURLM_OK);

        $out = [];
        foreach ($handles as $k => $ch) {
            $raw = curl_multi_getcontent($ch);
            $errno = curl_errno($ch);
            curl_multi_remove_handle($mh, $ch);
            try {
                $out[$k] = self::finish($ch, $errno ? false : $raw);
            } catch (UserError $e) {
                $out[$k] = $e;
            }
        }
        curl_multi_close($mh);
        return $out;
    }

    private static function encode(array $body): string
    {
        return (string)json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private static function handle(string $method, string $url, array $headers, ?string $body, int $timeout): \CurlHandle
    {
        if (!function_exists('curl_init')) {
            throw new UserError('Sunucuda PHP cURL eklentisi kapalı. Hosting panelinden açılması gerekiyor.');
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => array_merge(['Accept: application/json', 'User-Agent: VexaAsistan/' . VEXA_VERSION], $headers),
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => $timeout,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        return $ch;
    }

    private static function finish(\CurlHandle $ch, string|false $raw): array
    {
        if ($raw === false) {
            $err = curl_error($ch);
            curl_close($ch);
            throw new UserError('Sunucuya ulaşılamadı: ' . ($err !== '' ? $err : 'bağlantı hatası'));
        }
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        $data = json_decode($raw, true);
        return [$code, $data ?? $raw];
    }

    public static function errorMessage(int $code, mixed $res): string
    {
        if (is_array($res) && array_is_list($res) && isset($res[0]) && is_array($res[0])) {
            $res = $res[0];
        }
        $msg = null;
        if (is_array($res)) {
            $err = $res['error'] ?? null;
            $msg = is_array($err) ? ($err['message'] ?? json_encode($err, JSON_UNESCAPED_UNICODE)) : $err;
            $msg ??= $res['message'] ?? $res['detail'] ?? null;
        } elseif (is_string($res)) {
            $msg = mb_substr(trim(strip_tags($res)), 0, 200);
        }
        if (is_string($msg) && mb_strlen($msg) > 300) {
            $msg = mb_substr($msg, 0, 300) . '…';
        }
        $hint = match (true) {
            $code === 401, $code === 403 => ' (API anahtarı hatalı veya yetkisiz olabilir)',
            $code === 402 => ' (hesapta bakiye/kredi yok olabilir)',
            $code === 404 => ' (model adı hatalı olabilir)',
            $code === 429 => ' (istek sınırı veya ücretsiz hak doldu)',
            $code >= 500 => ' (sağlayıcı tarafında geçici sorun)',
            default => '',
        };
        return "HTTP $code: " . (is_string($msg) && $msg !== '' ? $msg : 'bilinmeyen hata') . $hint;
    }
}
