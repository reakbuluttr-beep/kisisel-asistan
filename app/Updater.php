<?php
declare(strict_types=1);

namespace Vexa;

defined('VEXA') || exit;

/**
 * Uygulama içinden zip ile güncelleme.
 * - Yalnızca giriş yapmış kullanıcı, şifresini tekrar girerek yapabilir.
 * - Paket kökünde vexa-package.json olmalı ve sürüm mevcut sürümden yeni olmalı.
 * - data/ klasörüne asla dokunulmaz; güncellemeden önce otomatik yedek alınır.
 */
final class Updater
{
    private const KEEP_BACKUPS = 5;
    private const MAX_ZIP_BYTES = 30 * 1024 * 1024;

    public static function apply(string $zipPath, string $password): array
    {
        if (!Auth::verifyPassword($password)) {
            throw new UserError('Şifre yanlış.');
        }
        self::requireZip();
        if (!is_file($zipPath) || filesize($zipPath) > self::MAX_ZIP_BYTES) {
            throw new UserError('Dosya yüklenemedi ya da çok büyük.');
        }
        $zip = new \ZipArchive();
        if ($zip->open($zipPath) !== true) {
            throw new UserError('Bu dosya geçerli bir zip değil.');
        }
        try {
            $pkg = json_decode((string)$zip->getFromName('vexa-package.json'), true);
            if (!is_array($pkg) || ($pkg['app'] ?? '') !== VEXA_APP_ID || !preg_match('/^\d+\.\d+\.\d+$/', (string)($pkg['version'] ?? ''))) {
                throw new UserError('Bu dosya bir Vexa Asistan güncelleme paketi değil.');
            }
            $new = $pkg['version'];
            if (version_compare($new, VEXA_VERSION, '<=')) {
                throw new UserError("Bu paket ($new) kurulu sürümden (" . VEXA_VERSION . ') yeni değil.');
            }
            $entries = self::validateEntries($zip);
            $backup = self::backup();
            self::extract($zip, $entries);
        } finally {
            $zip->close();
        }
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }
        Ofis::log('guncelleyici', 'Önce yedeği aldım, sonra sürümü güncelledim: ' . VEXA_VERSION . " → $new.");
        return ['version' => $new, 'backup' => basename($backup)];
    }

    /** En son yedeği geri yükler. */
    public static function rollback(string $password): array
    {
        if (!Auth::verifyPassword($password)) {
            throw new UserError('Şifre yanlış.');
        }
        self::requireZip();
        $backups = self::backups();
        if (!$backups) {
            throw new UserError('Geri dönülecek yedek yok.');
        }
        $file = end($backups);
        $zip = new \ZipArchive();
        if ($zip->open($file) !== true) {
            throw new UserError('Yedek dosyası açılamadı.');
        }
        try {
            $entries = self::validateEntries($zip);
            self::extract($zip, $entries);
            $ver = json_decode((string)$zip->getFromName('vexa-package.json'), true)['version'] ?? '?';
        } finally {
            $zip->close();
        }
        @unlink($file); // aynı yedeğe iki kez dönülmesin
        Ofis::log('guncelleyici', "Son yedeğe geri döndüm (sürüm $ver).");
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }
        return ['version' => $ver];
    }

    public static function backups(): array
    {
        $list = glob(VEXA_DATA . '/backups/*.zip') ?: [];
        sort($list);
        return $list;
    }

    private static function requireZip(): void
    {
        if (!class_exists(\ZipArchive::class)) {
            throw new UserError('Sunucuda PHP zip eklentisi kapalı. Hosting panelinden "zip" eklentisini aç.');
        }
    }

    /** Zip içindeki her dosya yolunu denetler, güvenli olanları döndürür. */
    private static function validateEntries(\ZipArchive $zip): array
    {
        $entries = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string)$zip->getNameIndex($i);
            if ($name === '' || str_ends_with($name, '/')) {
                continue;
            }
            $parts = explode('/', $name);
            if (str_contains($name, '\\') || str_contains($name, "\0") || str_starts_with($name, '/')
                || preg_match('/^[a-zA-Z]:/', $name) || in_array('..', $parts, true) || in_array('.', $parts, true)) {
                throw new UserError("Pakette güvensiz dosya yolu var: $name");
            }
            if ($parts[0] === 'data' || $parts[0] === '.git') {
                continue; // kullanıcı verisine asla yazma
            }
            $entries[$i] = $name;
        }
        if (!in_array('index.php', $entries, true) || !in_array('app/bootstrap.php', $entries, true)) {
            throw new UserError('Paket eksik görünüyor (index.php veya app/bootstrap.php yok).');
        }
        return $entries;
    }

    private static function extract(\ZipArchive $zip, array $entries): void
    {
        // Önce hepsini geçici dosyalara yaz, sonra yerlerine taşı:
        // yarıda kalırsa uygulama karışık sürümde kalmasın.
        $staged = [];
        try {
            foreach ($entries as $i => $name) {
                $target = VEXA_ROOT . '/' . $name;
                $dir = dirname($target);
                if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
                    throw new UserError("Klasör oluşturulamadı: " . dirname($name));
                }
                $content = $zip->getFromIndex($i);
                if ($content === false) {
                    throw new UserError("Pakette okunamayan dosya: $name");
                }
                $tmp = $target . '.vexa-new';
                if (file_put_contents($tmp, $content) === false) {
                    throw new UserError("Dosya yazılamadı: $name (izinleri kontrol et)");
                }
                $staged[$tmp] = $target;
            }
        } catch (\Throwable $e) {
            foreach (array_keys($staged) as $tmp) {
                @unlink($tmp);
            }
            throw $e;
        }
        foreach ($staged as $tmp => $target) {
            if (!@rename($tmp, $target)) {
                throw new UserError('Dosya değiştirilemedi: ' . substr($target, strlen(VEXA_ROOT) + 1)
                    . '. Ayarlar > Güncelleme bölümünden son yedeğe dönebilirsin.');
            }
        }
    }

    /** Mevcut uygulama dosyalarını (data/ hariç) yedekler. */
    private static function backup(): string
    {
        $dir = VEXA_DATA . '/backups';
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new UserError('Yedek klasörü oluşturulamadı.');
        }
        // Tahmin edilemeyen ad: sunucu .htaccess'i yok saysa bile indirilemesin.
        $file = $dir . '/' . date('Ymd-His') . '-v' . VEXA_VERSION . '-' . bin2hex(random_bytes(8)) . '.zip';
        $zip = new \ZipArchive();
        if ($zip->open($file, \ZipArchive::CREATE | \ZipArchive::EXCL) !== true) {
            throw new UserError('Yedek dosyası oluşturulamadı.');
        }
        $root = VEXA_ROOT;
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::LEAVES_ONLY
        );
        foreach ($it as $f) {
            /** @var \SplFileInfo $f */
            if (!$f->isFile()) {
                continue;
            }
            $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($root) + 1));
            $top = explode('/', $rel)[0];
            if ($top === 'data' || $top === '.git' || str_ends_with($rel, '.vexa-new')) {
                continue;
            }
            $zip->addFile($f->getPathname(), $rel);
        }
        $zip->addFromString('vexa-package.json', json_encode(['app' => VEXA_APP_ID, 'version' => VEXA_VERSION]));
        if (!$zip->close()) {
            throw new UserError('Yedek kaydedilemedi.');
        }
        $all = self::backups();
        while (count($all) > self::KEEP_BACKUPS) {
            @unlink(array_shift($all));
        }
        return $file;
    }
}
