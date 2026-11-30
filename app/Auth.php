<?php
declare(strict_types=1);

namespace Vexa;

defined('VEXA') || exit;

/** Tek kullanıcılı giriş: şifre + 1 yıllık "beni hatırla" çerezi. */
final class Auth
{
    private const REMEMBER_COOKIE = 'vexa_r';
    private const REMEMBER_DAYS = 365;
    private const MAX_FAILS = 5;
    private const LOCK_SECONDS = 300;

    public static function start(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        session_name('vexa_s');
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => base_path(),
            'secure' => is_https(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
    }

    public static function csrf(): string
    {
        if (empty($_SESSION['csrf'])) {
            $_SESSION['csrf'] = bin2hex(random_bytes(16));
        }
        return $_SESSION['csrf'];
    }

    public static function checkCsrf(?string $token): bool
    {
        return is_string($token) && !empty($_SESSION['csrf']) && hash_equals($_SESSION['csrf'], $token);
    }

    public static function check(): bool
    {
        if (!empty($_SESSION['auth'])) {
            return true;
        }
        $cookie = $_COOKIE[self::REMEMBER_COOKIE] ?? '';
        if (!is_string($cookie) || strlen($cookie) !== 64) {
            return false;
        }
        $hash = hash('sha256', $cookie);
        $cfg = Store::read('config');
        foreach ($cfg['remember'] ?? [] as $t) {
            if (hash_equals($t['hash'], $hash) && $t['expires'] > time()) {
                session_regenerate_id(true);
                $_SESSION['auth'] = true;
                return true;
            }
        }
        return false;
    }

    public static function verifyPassword(string $password): bool
    {
        $cfg = Store::read('config');
        return isset($cfg['password_hash']) && password_verify($password, $cfg['password_hash']);
    }

    public static function login(string $password): void
    {
        $fails = Store::read('auth_fails', ['count' => 0, 'last' => 0]);
        if ($fails['count'] >= self::MAX_FAILS && time() - $fails['last'] < self::LOCK_SECONDS) {
            $wait = (int)ceil((self::LOCK_SECONDS - (time() - $fails['last'])) / 60);
            throw new UserError("Çok fazla hatalı deneme. $wait dakika sonra tekrar dene.");
        }
        if (!self::verifyPassword($password)) {
            $count = (time() - $fails['last'] < self::LOCK_SECONDS) ? $fails['count'] + 1 : 1;
            Store::write('auth_fails', ['count' => $count, 'last' => time()]);
            throw new UserError('Şifre yanlış.');
        }
        Store::write('auth_fails', ['count' => 0, 'last' => 0]);
        session_regenerate_id(true);
        $_SESSION['auth'] = true;

        $token = bin2hex(random_bytes(32));
        $expires = time() + self::REMEMBER_DAYS * 86400;
        Store::update('config', static function (array &$cfg) use ($token, $expires): void {
            $list = array_values(array_filter($cfg['remember'] ?? [], static fn($t) => $t['expires'] > time()));
            $list[] = ['hash' => hash('sha256', $token), 'expires' => $expires];
            $cfg['remember'] = array_slice($list, -10);
        });
        setcookie(self::REMEMBER_COOKIE, $token, [
            'expires' => $expires,
            'path' => base_path(),
            'secure' => is_https(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    public static function logout(): void
    {
        $cookie = $_COOKIE[self::REMEMBER_COOKIE] ?? '';
        if (is_string($cookie) && $cookie !== '') {
            $hash = hash('sha256', $cookie);
            Store::update('config', static function (array &$cfg) use ($hash): void {
                $cfg['remember'] = array_values(array_filter(
                    $cfg['remember'] ?? [],
                    static fn($t) => !hash_equals($t['hash'], $hash)
                ));
            });
        }
        setcookie(self::REMEMBER_COOKIE, '', ['expires' => 1, 'path' => base_path()]);
        $_SESSION = [];
        session_destroy();
    }

    public static function changePassword(string $current, string $new): void
    {
        if (!self::verifyPassword($current)) {
            throw new UserError('Mevcut şifre yanlış.');
        }
        if (mb_strlen($new) < 6) {
            throw new UserError('Yeni şifre en az 6 karakter olmalı.');
        }
        Store::update('config', static function (array &$cfg) use ($new): void {
            $cfg['password_hash'] = password_hash($new, PASSWORD_DEFAULT);
            $cfg['remember'] = []; // diğer cihazlardaki oturumlar kapanır
        });
    }
}
