<?php
declare(strict_types=1);

namespace Vexa\Ai;

use Vexa\Context;
use Vexa\Ofis;
use Vexa\Store;
use Vexa\Tools;
use Vexa\UserError;

defined('VEXA') || exit;

final class Providers
{
    /** type: openai = OpenAI uyumlu /chat/completions, anthropic = Claude Messages API */
    public static function all(): array
    {
        return [
            'claude' => ['ad' => 'Claude', 'type' => 'anthropic', 'base' => 'https://api.anthropic.com/v1',
                'model' => 'claude-opus-5-5', 'anahtar_adresi' => 'console.anthropic.com'],
            'gemini' => ['ad' => 'Gemini', 'type' => 'openai', 'base' => 'https://generativelanguage.googleapis.com/v1beta/openai',
                'model' => '', 'anahtar_adresi' => 'aistudio.google.com'],
            'grok' => ['ad' => 'Grok', 'type' => 'openai', 'base' => 'https://api.x.ai/v1',
                'model' => '', 'anahtar_adresi' => 'console.x.ai'],
            'groq' => ['ad' => 'Groq', 'type' => 'openai', 'base' => 'https://api.groq.com/openai/v1',
                'model' => '', 'anahtar_adresi' => 'console.groq.com'],
            'deepseek' => ['ad' => 'DeepSeek', 'type' => 'openai', 'base' => 'https://api.deepseek.com/v1',
                'model' => '', 'anahtar_adresi' => 'platform.deepseek.com'],
            'openrouter' => ['ad' => 'OpenRouter', 'type' => 'openai', 'base' => 'https://openrouter.ai/api/v1',
                'model' => '', 'anahtar_adresi' => 'openrouter.ai/keys'],
            'nvidia' => ['ad' => 'NVIDIA', 'type' => 'openai', 'base' => 'https://integrate.api.nvidia.com/v1',
                'model' => '', 'anahtar_adresi' => 'build.nvidia.com'],
            'custom' => ['ad' => 'Özel adres', 'type' => 'openai', 'base' => '',
                'model' => '', 'anahtar_adresi' => ''],
        ];
    }

    /** Sağlayıcının tam yapılandırması; eksikse neyin eksik olduğunu söyleyen hata. */
    public static function resolve(string $id, ?array $cfg = null): array
    {
        $cfg ??= Store::read('config');
        $ai = $cfg['ai'] ?? [];
        $all = self::all();
        if (!isset($all[$id])) {
            throw new UserError('Bilinmeyen sağlayıcı.');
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
            throw new UserError($p['ad'] . ' için API anahtarı girilmemiş.');
        }
        if ($p['model'] === '') {
            throw new UserError($p['ad'] . ' için model seçilmemiş.');
        }
        return $p;
    }

    /** Ayarlardaki sıraya göre kullanılabilir sağlayıcılar. */
    public static function chain(): array
    {
        $cfg = Store::read('config');
        $out = [];
        foreach ($cfg['ai']['chain'] ?? [] as $id) {
            try {
                $out[] = self::resolve((string)$id, $cfg);
            } catch (UserError) {
                // eksik ayarlı sağlayıcı atlanır
            }
        }
        return $out;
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
     * Sohbet turu. Sıradaki ilk yapay zekâ cevap verir; hata verirse bir sonrakine geçilir.
     * $debate true ise önce bütün aktif yapay zekâların görüşü alınır.
     * @return array{text:string, actions:string[], provider:string, notes:string[], opinions:array}
     */
    public static function chat(array $history, bool $debate = false): array
    {
        $chain = self::chain();
        if (!$chain) {
            throw new UserError('Ayarlar > Yapay zekâ bölümünden en az bir yapay zekâ ekle (anahtar ve model ile).');
        }
        $system = Context::systemParts();
        $opinions = [];
        $notes = [];
        if ($debate) {
            if (count($chain) < 2) {
                $notes[] = 'Tartışma için en az 2 yapay zekâ aktif olmalı; tek yapay zekâ cevap verdi.';
            } else {
                $opinions = self::collectOpinions($chain, $system, $history);
                $system[1] .= "\n\n" . self::debateBrief($opinions);
            }
        }
        $res = self::withFallback($chain, $system, $history);
        $res['notes'] = array_merge($notes, $res['notes']);
        $res['opinions'] = $opinions;
        return $res;
    }

    private static function withFallback(array $chain, array $system, array $history): array
    {
        $actions = [];
        $exec = static function (string $name, array $args) use (&$actions): array {
            return Tools::run($name, $args, $actions);
        };
        $tools = Tools::definitions();
        $failed = [];
        foreach ($chain as $p) {
            $sys = $system;
            if ($actions) {
                // Önceki deneme araç çalıştırıp yarıda kaldıysa aynı işi tekrarlamasın.
                $sys[1] .= "\n\n## Not\nÖnceki bir yapay zekâ denemesi yarıda kaldı ama şu işlemler zaten yapıldı, tekrarlama: "
                    . implode('; ', $actions);
            }
            $aid = 'yz_' . $p['id'];
            Ofis::busy($aid, true);
            try {
                $text = $p['type'] === 'anthropic'
                    ? Anthropic::run($p, $sys, $history, $tools, $exec)
                    : OpenAiCompat::run($p, $sys, $history, $tools, $exec);
                Ofis::busy($aid, false);
                Ofis::log($aid, 'Mesajı cevapladım' . ($actions ? ' ve ' . count($actions) . ' kayıt yaptım.' : '.'));
                $notes = array_map(static fn($f) => $f . ' Sıradaki yapay zekâya geçildi.', $failed);
                return ['text' => $text, 'actions' => $actions, 'provider' => $p['ad'] . ' · ' . $p['model'], 'notes' => $notes];
            } catch (UserError $e) {
                Ofis::busy($aid, false);
                $failed[] = $p['ad'] . ' hata verdi (' . $e->getMessage() . ').';
                $code = preg_match('/HTTP (\d{3})/', $e->getMessage(), $m) ? " (HTTP {$m[1]})" : '';
                Ofis::log($aid, "Hata verdim$code, işi sıradakine bıraktım.", 'hata');
                $nextP = $chain[array_search($p, $chain, true) + 1] ?? null;
                if ($nextP) {
                    Ofis::message($aid, 'yz_' . $nextP['id'], "Cevap veremedim$code, bu mesajı sen devralır mısın?");
                }
            }
        }
        throw new UserError("Hiçbir yapay zekâ cevap veremedi:\n" . implode("\n", $failed));
    }

    /** Tartışmanın 1. turu: herkes aynı anda, araçsız, kendi önerisini yazar. */
    private static function collectOpinions(array $chain, array $system, array $history): array
    {
        $sys = $system;
        $sys[1] .= "\n\n# TARTIŞMA MODU (1. tur)\nKullanıcı bu soruyu birkaç yapay zekâya birden sordu. Sen de bir katılımcısın. "
            . "Kendi önerini gerekçesiyle, kısa ve somut yaz (en fazla 200 kelime). Bu turda araç kullanamazsın ve kayıt yapamazsın; "
            . "kaydettiğini söyleme. Selamlama ve soru sorma, doğrudan önerini yaz.";
        $requests = [];
        foreach ($chain as $k => $p) {
            $requests[$k] = $p['type'] === 'anthropic'
                ? Anthropic::single($p, $sys, $history)
                : OpenAiCompat::single($p, $sys, $history);
        }
        foreach ($chain as $p) {
            Ofis::busy('yz_' . $p['id'], true);
        }
        $results = Http::multiPost($requests);
        foreach ($chain as $p) {
            Ofis::busy('yz_' . $p['id'], false);
        }
        $lead = 'yz_' . $chain[0]['id'];
        $out = [];
        foreach ($chain as $k => $p) {
            $r = $results[$k];
            $op = ['ad' => $p['ad'], 'model' => $p['model'], 'text' => '', 'error' => ''];
            try {
                if ($r instanceof UserError) {
                    throw $r;
                }
                $text = $p['type'] === 'anthropic' ? Anthropic::parse($r[0], $r[1]) : OpenAiCompat::parse($r[0], $r[1]);
                $op['text'] = mb_substr($text, 0, 2500);
                if ($op['text'] === '') {
                    $op['error'] = 'Boş cevap verdi.';
                }
            } catch (UserError $e) {
                $op['error'] = $e->getMessage();
            }
            $aid = 'yz_' . $p['id'];
            if ($op['error'] === '') {
                $words = count(preg_split('/\s+/u', trim($op['text'])) ?: []);
                Ofis::log($aid, "Tartışmada görüşümü verdim ($words kelime).");
                if ($aid !== $lead) {
                    Ofis::message($aid, $lead, 'Tartışma için görüşümü yazdım, birleştirmen için sende.');
                }
            } else {
                Ofis::log($aid, 'Tartışmaya katılamadım, hata verdim.', 'hata');
            }
            $out[] = $op;
        }
        return $out;
    }

    private static function debateBrief(array $opinions): string
    {
        $L = ['# TARTIŞMA MODU (2. tur)', 'Bu soruyu birden fazla yapay zekâya sordum. Görüşleri aşağıda:'];
        $ok = 0;
        foreach ($opinions as $op) {
            if ($op['text'] !== '') {
                $ok++;
                $L[] = "\n### {$op['ad']} ({$op['model']})\n{$op['text']}";
            }
        }
        if ($ok === 0) {
            return "# TARTIŞMA MODU\nDiğer yapay zekâlardan görüş alınamadı. Soruyu kendin cevapla ve bunu kısaca belirt.";
        }
        $L[] = "\nGörevin: Bu görüşleri değerlendir. Önce ortak noktaları, sonra ayrıldıkları yeri tek bir kısa bölümde söyle "
            . '(hangi yapay zekâ ne dedi, adlarıyla). Sonra kendi kararınla tek ve net bir sonuç ver. Gerekiyorsa ve kullanıcı onay verdiyse '
            . 'araçlarla kaydet; büyük değişiklikleri (ör. haftalık program) önce öner, onay gelince kaydet.';
        return implode("\n", $L);
    }

    /** Bağlantı testi: araçsız kısa bir istek. */
    public static function test(string $id): string
    {
        $p = self::resolve($id);
        $history = [['role' => 'user', 'content' => 'Bağlantı testi. Sadece "Tamam" yaz.']];
        $noop = static fn(): array => [];
        $system = ['Kısa cevap ver.', ''];
        return $p['type'] === 'anthropic'
            ? Anthropic::run($p, $system, $history, [], $noop)
            : OpenAiCompat::run($p, $system, $history, [], $noop);
    }
}
