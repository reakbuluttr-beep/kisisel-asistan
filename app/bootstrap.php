<?php
declare(strict_types=1);

namespace Vexa;

define('VEXA', true);
define('VEXA_ROOT', dirname(__DIR__));
define('VEXA_DATA', VEXA_ROOT . '/data');
define('VEXA_VERSION', require __DIR__ . '/version.php');
define('VEXA_APP_ID', 'vexa-asistan');

spl_autoload_register(static function (string $class): void {
    if (!str_starts_with($class, 'Vexa\\')) {
        return;
    }
    $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, 5)) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

/** Kullanıcıya gösterilebilecek hata. */
final class UserError extends \RuntimeException
{
}

function boot(): void
{
    $cfg = Store::exists('config') ? Store::read('config') : [];
    $tz = $cfg['timezone'] ?? 'Europe/Istanbul';
    if (!@date_default_timezone_set($tz)) {
        date_default_timezone_set('Europe/Istanbul');
    }
    if (!headers_sent()) {
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: same-origin');
        header("Content-Security-Policy: frame-ancestors 'none'");
    }
}

function now(): \DateTimeImmutable
{
    return new \DateTimeImmutable('now');
}

function new_id(): string
{
    return bin2hex(random_bytes(6));
}

function is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
        || (($_SERVER['SERVER_PORT'] ?? '') === '443');
}

/** Uygulamanın kurulu olduğu klasörün web yolu, sonunda / ile. */
function base_path(): string
{
    $dir = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/'));
    return rtrim($dir, '/') . '/';
}

function e(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function json_out(mixed $data, int $code = 200): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function tr_day(\DateTimeInterface $d): string
{
    return ['Pazar', 'Pazartesi', 'Salı', 'Çarşamba', 'Perşembe', 'Cuma', 'Cumartesi'][(int)$d->format('w')];
}

function valid_date(?string $s): bool
{
    if ($s === null || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) {
        return false;
    }
    [$y, $m, $d] = array_map('intval', explode('-', $s));
    return checkdate($m, $d, $y);
}

function valid_time(?string $s): bool
{
    return $s !== null && (bool)preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $s);
}

function str_limit(string $s, int $max): string
{
    $s = trim($s);
    return mb_strlen($s) > $max ? mb_substr($s, 0, $max) : $s;
}
