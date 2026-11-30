<?php
declare(strict_types=1);

namespace Vexa;

defined('VEXA') || exit;

/**
 * Veritabanı yerine data/ klasöründe JSON dosyaları.
 * Her dosya "<?php exit; ?>" ile başlar; sunucu .htaccess'i yok saysa bile
 * dosya tarayıcıdan açıldığında içerik görünmez.
 */
final class Store
{
    private const HEAD = "<?php exit; ?>\n";

    public static function path(string $name): string
    {
        if (!preg_match('/^[a-z0-9_]+$/', $name)) {
            throw new \InvalidArgumentException('Geçersiz kayıt adı');
        }
        return VEXA_DATA . '/' . $name . '.php';
    }

    public static function exists(string $name): bool
    {
        return is_file(self::path($name));
    }

    public static function read(string $name, array $default = []): array
    {
        $path = self::path($name);
        if (!is_file($path)) {
            return $default;
        }
        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new \RuntimeException("Kayıt okunamadı: $name");
        }
        if (str_starts_with($raw, self::HEAD)) {
            $raw = substr($raw, strlen(self::HEAD));
        }
        if (trim($raw) === '') {
            return $default;
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            // Bozuk dosyanın üzerine boş veri yazmamak için dur.
            throw new \RuntimeException("Kayıt dosyası bozuk: $name");
        }
        return $data;
    }

    public static function write(string $name, array $data): void
    {
        self::ensureDir();
        $path = self::path($name);
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            throw new \RuntimeException('Veri kaydedilemedi (JSON)');
        }
        $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (file_put_contents($tmp, self::HEAD . $json, LOCK_EX) === false) {
            throw new \RuntimeException("Kayıt yazılamadı: $name (data klasörü yazılabilir mi?)");
        }
        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            throw new \RuntimeException("Kayıt yazılamadı: $name");
        }
    }

    /**
     * Kilitleyerek oku-değiştir-yaz. $fn veriyi referansla alır ve
     * istediği değeri döndürür.
     */
    public static function update(string $name, callable $fn, array $default = []): mixed
    {
        self::ensureDir();
        $lock = fopen(VEXA_DATA . '/.lock_' . $name, 'c');
        if ($lock === false) {
            throw new \RuntimeException('Kilit dosyası açılamadı');
        }
        try {
            flock($lock, LOCK_EX);
            $data = self::read($name, $default);
            $result = $fn($data);
            self::write($name, $data);
            return $result;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public static function ensureDir(): void
    {
        if (!is_dir(VEXA_DATA)) {
            if (!@mkdir(VEXA_DATA, 0755, true) && !is_dir(VEXA_DATA)) {
                throw new \RuntimeException('data klasörü oluşturulamadı');
            }
        }
        $ht = VEXA_DATA . '/.htaccess';
        if (!is_file($ht)) {
            @file_put_contents($ht, "<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n  Deny from all\n</IfModule>\n");
            @file_put_contents(VEXA_DATA . '/index.html', '');
        }
    }
}
