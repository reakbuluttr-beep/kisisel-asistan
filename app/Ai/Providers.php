<?php
declare(strict_types=1);

namespace Vexa\Ai;

use Vexa\Store;
use Vexa\UserError;

defined('VEXA') || exit;

final class Providers
{
    /** type: openai = OpenAI uyumlu /chat/completions, anthropic = Claude Messages API */
    public static function all(): array
    {
        return [
            'claude' => ['ad' => 'Claude (Anthropic)', 'type' => 'anthropic', 'base' => 'https://api.anthropic.com/v1',
                'model' => 'claude-opus-5-5', 'anahtar_adresi' => 'console.anthropic.com'],
            'gemini' => ['ad' => 'Google Gemini', 'type' => 'openai', 'base' => 'https://generativelanguage.googleapis.com/v1beta/openai',
                'model' => '', 'anahtar_adresi' => 'aistudio.google.com'],
            'grok' => ['ad' => 'Grok (xAI)', 'type' => 'openai', 'base' => 'https://api.x.ai/v1',
                'model' => '', 'anahtar_adresi' => 'console.x.ai'],
            'groq' => ['ad' => 'Groq', 'type' => 'openai', 'base' => 'https://api.groq.com/openai/v1',
                'model' => '', 'anahtar_adresi' => 'console.groq.com'],
            'deepseek' => ['ad' => 'DeepSeek', 'type' => 'openai', 'base' => 'https://api.deepseek.com/v1',
                'model' => '', 'anahtar_adresi' => 'platform.deepseek.com'],
            'openrouter' => ['ad' => 'OpenRouter', 'type' => 'openai', 'base' => 'https://openrouter.ai/api/v1',
                'model' => '', 'anahtar_adresi' => 'openrouter.ai/keys'],
            'nvidia' => ['ad' => 'NVIDIA', 'type' => 'openai', 'base' => 'https://integrate.api.nvidia.com/v1',
                'model' => '', 'anahtar_adresi' => 'build.nvidia.com'],
            'custom' => ['ad' => 'Özel (OpenAI uyumlu adres)', 'type' => 'openai', 'base' => '',
                'model' => '', 'anahtar_adresi' => ''],
        ];
    }

    /** Ayarlardan seçili ya da verilen sağlayıcının tam yapılandırması. */
    public static function resolve(?string $id = null): array
    {
        $cfg = Store::read('config');
        $ai = $cfg['ai'] ?? [];
        $id ??= $ai['provider'] ?? '';
        $all = self::all();
        if (!isset($all[$id])) {
            throw new UserError('Ayarlar > Yapay zekâ bölümünden bir sağlayıcı seç.');
        }
        $p = $all[$id];
        $p['id'] = $id;
        $p['key'] = (string)($ai['keys'][$id] ?? '');
        $p['model'] = (string)(($ai['models'][$id] ?? '') ?: $p['model']);
        if ($id === 'custom') {
            $p['base'] = rtrim((string)($ai['custom_base'] ?? ''), '/');
        }
        // Test için adres değiştirme (yalnızca config'te elle yazılırsa).
        if (!empty($ai['base_override'][$id])) {
            $p['base'] = rtrim((string)$ai['base_override'][$id], '/');
        }
        if ($p['base'] === '') {
            throw new UserError('Özel sağlayıcı için API adresi girilmemiş.');
        }
        if ($p['key'] === '') {
            throw new UserError($p['ad'] . ' için API anahtarı girilmemiş (Ayarlar > Yapay zekâ).');
        }
        if ($p['model'] === '') {
            throw new UserError($p['ad'] . ' için model seçilmemiş (Ayarlar > Yapay zekâ > Modelleri getir).');
        }
        return $p;
    }

    /** Sağlayıcının model listesi. */
    public static function models(string $id): array
    {
        $cfg = Store::read('config');
        $all = self::all();
        if (!isset($all[$id])) {
            throw new UserError('Bilinmeyen sağlayıcı.');
        }
        $key = (string)($cfg['ai']['keys'][$id] ?? '');
        if ($key === '') {
            throw new UserError('Önce API anahtarını kaydet.');
        }
        $base = $id === 'custom' ? rtrim((string)($cfg['ai']['custom_base'] ?? ''), '/') : $all[$id]['base'];
        if (!empty($cfg['ai']['base_override'][$id])) {
            $base = rtrim((string)$cfg['ai']['base_override'][$id], '/');
        }
        if ($all[$id]['type'] === 'anthropic') {
            [$code, $res] = Http::get($base . '/models?limit=100', Anthropic::headers($key));
        } else {
            [$code, $res] = Http::get($base . '/models', ['Authorization: Bearer ' . $key]);
        }
        if ($code >= 400) {
            throw new UserError('Model listesi alınamadı: ' . Http::errorMessage($code, $res));
        }
        $ids = [];
        foreach ($res['data'] ?? $res['models'] ?? [] as $m) {
            $mid = $m['id'] ?? $m['name'] ?? null;
            if (is_string($mid)) {
                $ids[] = preg_replace('#^models/#', '', $mid);
            }
        }
        sort($ids);
        return array_values(array_unique($ids));
    }

    /**
     * Sohbet turu: modeli araçlarla çalıştırır, araç çağrılarını yürütür.
     * @return array{text:string, actions:string[]}
     */
    public static function chat(array $history): array
    {
        $p = self::resolve();
        $system = \Vexa\Context::systemParts();
        $actions = [];
        $exec = static function (string $name, array $args) use (&$actions): array {
            return \Vexa\Tools::run($name, $args, $actions);
        };
        $tools = \Vexa\Tools::definitions();
        $text = $p['type'] === 'anthropic'
            ? Anthropic::run($p, $system, $history, $tools, $exec)
            : OpenAiCompat::run($p, $system, $history, $tools, $exec);
        return ['text' => $text, 'actions' => $actions];
    }

    /** Bağlantı testi: araçsız kısa bir istek. */
    public static function test(): string
    {
        $p = self::resolve();
        $history = [['role' => 'user', 'content' => 'Bağlantı testi. Sadece "Tamam" yaz.']];
        $noop = static fn(): array => [];
        $system = ['Kısa cevap ver.', ''];
        return $p['type'] === 'anthropic'
            ? Anthropic::run($p, $system, $history, [], $noop)
            : OpenAiCompat::run($p, $system, $history, [], $noop);
    }
}
