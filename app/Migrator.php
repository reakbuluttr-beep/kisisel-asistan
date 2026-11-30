<?php
declare(strict_types=1);

namespace Vexa;

defined('VEXA') || exit;

/**
 * Veri biçimi değişiklikleri. app/migrations/0001_ad.php dosyaları sırayla
 * bir kez çalışır; son çalışan numara config'teki "schema" alanında tutulur.
 * Her göç dosyası çağrılabilir bir fonksiyon döndürür.
 */
final class Migrator
{
    public static function run(): void
    {
        $files = glob(__DIR__ . '/migrations/[0-9][0-9][0-9][0-9]_*.php') ?: [];
        if (!$files) {
            return;
        }
        sort($files);
        $cfg = Store::read('config');
        $current = (int)($cfg['schema'] ?? 0);
        foreach ($files as $file) {
            $n = (int)substr(basename($file), 0, 4);
            if ($n <= $current) {
                continue;
            }
            $fn = require $file;
            if (is_callable($fn)) {
                $fn();
            }
            Store::update('config', static function (array &$c) use ($n): void {
                $c['schema'] = $n;
            });
        }
    }
}
