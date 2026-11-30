<?php
// 1.1.0: tek sağlayıcı yerine sıralı yedek listesi (chain) ve tanışma durumu.
namespace Vexa;

defined('VEXA') || exit;

return static function (): void {
    Store::update('config', static function (array &$c): void {
        $ai = $c['ai'] ?? [];
        if (!isset($ai['chain'])) {
            $chain = [];
            if (!empty($ai['provider'])) {
                $chain[] = $ai['provider'];
            }
            foreach (array_keys($ai['keys'] ?? []) as $id) {
                if (!in_array($id, $chain, true)) {
                    $chain[] = $id;
                }
            }
            $ai['chain'] = $chain;
        }
        unset($ai['provider']);
        $c['ai'] = $ai;
        if (!isset($c['onboarding'])) {
            $c['onboarding'] = count(Store::read('memory')) >= 8 ? 'bitti' : 'devam';
        }
    });
};
