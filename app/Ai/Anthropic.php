<?php
declare(strict_types=1);

namespace Vexa\Ai;

use Vexa\UserError;

defined('VEXA') || exit;

/** Claude: Anthropic Messages API (ham HTTP; paylaşımlı hostingde Composer yok). */
final class Anthropic
{
    private const MAX_ROUNDS = 8;
    private const API_VERSION = '2026-10-21';
    /** Reddetme durumunda sunucu tarafında yedek modele geçişi destekleyen modeller. */
    private const FALLBACK_MODELS = ['claude-fable-5-2', 'claude-fable-5-1', 'claude-opus-5-5', 'claude-opus-5', 'claude-sonnet-5-5'];

    public static function headers(string $key): array
    {
        return ['x-api-key: ' . $key, 'anthropic-version: ' . self::API_VERSION];
    }

    public static function run(array $p, array $system, array $history, array $tools, callable $exec): string
    {
        $messages = self::normalizeHistory($history);
        $headers = self::headers($p['key']);

        // Sabit kısım önbelleğe alınır; değişen bağlam ondan sonra gelir.
        $sys = [['type' => 'text', 'text' => $system[0], 'cache_control' => ['type' => 'ephemeral']]];
        if (trim($system[1] ?? '') !== '') {
            $sys[] = ['type' => 'text', 'text' => $system[1]];
        }
        $body = ['model' => $p['model'], 'max_tokens' => 16000, 'system' => $sys];
        if ($tools) {
            $body['tools'] = array_map(static fn($t) => [
                'name' => $t->name,
                'description' => $t->description,
                'input_schema' => $t->parameters,
            ], $tools);
        }
        if (in_array($p['model'], self::FALLBACK_MODELS, true)) {
            $headers[] = 'anthropic-beta: server-side-fallback-2026-07-01';
            $body['fallbacks'] = 'default';
        }

        for ($round = 0; $round < self::MAX_ROUNDS; $round++) {
            $body['messages'] = $messages;
            [$code, $res] = Http::post($p['base'] . '/messages', $headers, $body);
            if ($code >= 400 || !is_array($res)) {
                throw new UserError(Http::errorMessage($code, $res));
            }
            $content = $res['content'] ?? [];
            $stop = $res['stop_reason'] ?? '';
            $text = self::text($content);

            if ($stop === 'refusal') {
                return $text !== '' ? $text : 'Bu isteğe yanıt veremiyorum. Farklı bir şekilde sorabilir misin?';
            }
            if ($stop !== 'tool_use') {
                return $text;
            }

            // Asistanın içeriğini (düşünme blokları dahil) olduğu gibi geri gönder.
            $messages[] = ['role' => 'assistant', 'content' => $content];
            $results = [];
            foreach ($content as $block) {
                if (($block['type'] ?? '') !== 'tool_use') {
                    continue;
                }
                $input = is_array($block['input'] ?? null) ? $block['input'] : [];
                $result = $exec((string)$block['name'], $input);
                $results[] = [
                    'type' => 'tool_result',
                    'tool_use_id' => $block['id'],
                    'content' => json_encode($result, JSON_UNESCAPED_UNICODE),
                    'is_error' => ($result['ok'] ?? true) === false,
                ];
            }
            // Tüm sonuçlar tek kullanıcı mesajında.
            $messages[] = ['role' => 'user', 'content' => $results];
        }
        throw new UserError('Yapay zekâ çok fazla araç çağırdı, işlem durduruldu.');
    }

    private static function text(array $content): string
    {
        $parts = [];
        foreach ($content as $b) {
            if (($b['type'] ?? '') === 'text') {
                $parts[] = $b['text'];
            }
        }
        return trim(implode("\n", $parts));
    }

    /** Mesajlar user ile başlamalı ve roller sırayla gelmeli. */
    private static function normalizeHistory(array $history): array
    {
        $out = [];
        foreach ($history as $m) {
            if ($out === [] && $m['role'] !== 'user') {
                continue;
            }
            $last = count($out) - 1;
            if ($last >= 0 && $out[$last]['role'] === $m['role']) {
                $out[$last]['content'] .= "\n\n" . $m['content'];
            } else {
                $out[] = ['role' => $m['role'], 'content' => $m['content']];
            }
        }
        return $out;
    }
}
