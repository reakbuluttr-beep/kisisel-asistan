<?php
declare(strict_types=1);

namespace Vexa\Ai;

use Vexa\UserError;

defined('VEXA') || exit;

final class Http
{
    /** @return array{0:int,1:mixed} [HTTP kodu, çözülmüş JSON veya ham metin] */
    public static function post(string $url, array $headers, array $body, int $timeout = 150): array
    {
        $json = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return self::request('POST', $url, array_merge(['Content-Type: application/json'], $headers), $json, $timeout);
    }

    public static function get(string $url, array $headers, int $timeout = 30): array
    {
        return self::request('GET', $url, $headers, null, $timeout);
    }

    private static function request(string $method, string $url, array $headers, ?string $body, int $timeout): array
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
        $raw = curl_exec($ch);
        if ($raw === false) {
            $err = curl_error($ch);
            curl_close($ch);
            throw new UserError('Yapay zekâ sunucusuna ulaşılamadı: ' . $err);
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
        $hint = match (true) {
            $code === 401, $code === 403 => ' (API anahtarı hatalı veya yetkisiz olabilir)',
            $code === 402 => ' (hesapta bakiye/kredi yok olabilir)',
            $code === 404 => ' (model adı hatalı olabilir)',
            $code === 429 => ' (istek sınırı aşıldı, biraz bekle)',
            $code >= 500 => ' (sağlayıcı tarafında geçici sorun)',
            default => '',
        };
        return "HTTP $code: " . (is_string($msg) && $msg !== '' ? $msg : 'bilinmeyen hata') . $hint;
    }
}
