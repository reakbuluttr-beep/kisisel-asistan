<?php
declare(strict_types=1);

// Zamanlanmış işler (bildirimler, akşam kontrolü, günlük özet).
// Sunucunun cron'u bu adresi 5 dakikada bir çağırmalı. Adres ve komut: Ayarlar > Cron.
require __DIR__ . '/app/bootstrap.php';

use Vexa\{Cron, Store};
use function Vexa\{boot, json_out};

if (!Store::exists('config')) {
    json_out(['ok' => false, 'hata' => 'kurulum_yok'], 503);
}
boot();
\Vexa\Migrator::run();

$cli = PHP_SAPI === 'cli';
if (!$cli) {
    $given = $_GET['anahtar'] ?? '';
    if (!is_string($given) || !hash_equals(Cron::token(), $given)) {
        json_out(['ok' => false, 'hata' => 'yetkisiz'], 401);
    }
}
$source = $cli ? 'cli' : ((($_GET['kaynak'] ?? '') === 'test') ? 'test' : 'url');
json_out(Cron::run($source));
