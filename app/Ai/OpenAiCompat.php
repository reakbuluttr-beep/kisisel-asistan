<?php
declare(strict_types=1);

namespace Vexa\Ai;

use Vexa\UserError;

defined('VEXA') || exit;

/** Gemini, Grok, Groq, DeepSeek, OpenRouter, NVIDIA ve özel adresler. */
final class OpenAiCompat
{
    private const MAX_ROUNDS = 8;

    private static function headers(array $p): array
    {
        $h = ['Authorization: Bearer ' . $p['key']];
        if ($p['id'] === 'openrouter') {
            $h[] = 'X-Title: Vexa Asistan';
        }
        return $h;
    }

    private static function baseMessages(array $system, array $history): array
    {
        $messages = [['role' => 'system', 'content' => trim(implode("\n\n", $system))]];
        foreach ($history as $m) {
            $messages[] = ['role' => $m['role'], 'content' => $m['content']];
        }
        return $messages;
    }

    /** Araçsız tek istek (tartışma modunun 1. turu için). */
    public static function single(array $p, array $system, array $history): array
    {
        return [$p['base'] . '/chat/completions', self::headers($p),
            ['model' => $p['model'], 'messages' => self::baseMessages($system, $history)]];
    }

    public static function parse(int $code, mixed $res): string
    {
        if ($code >= 400 || !is_array($res)) {
            throw new UserError(Http::errorMessage($code, $res));
        }
        $msg = $res['choices'][0]['message'] ?? null;
        if (!is_array($msg)) {
            throw new UserError('Yapay zekâdan beklenmeyen yanıt geldi.');
        }
        return self::clean((string)($msg['content'] ?? ''));
    }

    public static function run(array $p, array $system, array $history, array $tools, callable $exec): string
    {
        $messages = self::baseMessages($system, $history);
        $headers = self::headers($p);
        $fnTools = array_map(static fn($t) => ['type' => 'function', 'function' => $t], $tools);
        $useTools = $fnTools !== [];

        for ($round = 0; $round < self::MAX_ROUNDS; $round++) {
            $body = ['model' => $p['model'], 'messages' => $messages];
            if ($useTools) {
                $body['tools'] = $fnTools;
                $body['tool_choice'] = 'auto';
            }
            [$code, $res] = Http::post($p['base'] . '/chat/completions', $headers, $body);

            if ($code >= 400 && $useTools && $round === 0 && self::looksLikeNoToolSupport($res)) {
                // Model araç desteklemiyor: araçsız devam et.
                $useTools = false;
                $messages[0]['content'] .= "\n\nNOT: Bu modelde araçlar çalışmıyor. Kayıt ekleyemez veya hafızaya yazamazsın; bunu gerektiğinde kullanıcıya söyle ve araç destekleyen bir model seçmesini öner.";
                $round--;
                continue;
            }
            if ($code >= 400 || !is_array($res)) {
                throw new UserError(Http::errorMessage($code, $res));
            }
            $msg = $res['choices'][0]['message'] ?? null;
            if (!is_array($msg)) {
                throw new UserError('Yapay zekâdan beklenmeyen yanıt geldi.');
            }
            $calls = $msg['tool_calls'] ?? [];
            if (!$calls) {
                return self::clean((string)($msg['content'] ?? ''));
            }

            // Çağrıları olduğu gibi geri gönder (Gemini'nin imza alanları korunur).
            $content = $msg['content'] ?? null;
            $messages[] = ['role' => 'assistant', 'content' => ($content === '' ? null : $content), 'tool_calls' => $calls];
            foreach ($calls as $call) {
                $name = (string)($call['function']['name'] ?? '');
                $argsRaw = $call['function']['arguments'] ?? '{}';
                $args = is_array($argsRaw) ? $argsRaw : json_decode((string)$argsRaw, true);
                $result = is_array($args)
                    ? $exec($name, $args)
                    : ['ok' => false, 'hata' => 'Araç argümanları geçerli JSON değil.'];
                $messages[] = [
                    'role' => 'tool',
                    'tool_call_id' => (string)($call['id'] ?? ''),
                    'content' => json_encode($result, JSON_UNESCAPED_UNICODE),
                ];
            }
        }
        throw new UserError('Yapay zekâ çok fazla araç çağırdı, işlem durduruldu.');
    }

    private static function looksLikeNoToolSupport(mixed $res): bool
    {
        $s = mb_strtolower(is_string($res) ? $res : (string)json_encode($res, JSON_UNESCAPED_UNICODE));
        return str_contains($s, 'tool') && (str_contains($s, 'support') || str_contains($s, 'not enabled') || str_contains($s, 'not available'));
    }

    /** Bazı modellerin yanıtına sızan düşünme etiketlerini temizler. */
    private static function clean(string $text): string
    {
        $text = preg_replace('#<think>.*?</think>#s', '', $text) ?? $text;
        return trim($text);
    }
}
