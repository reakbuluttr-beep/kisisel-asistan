<?php
declare(strict_types=1);

require __DIR__ . '/app/bootstrap.php';

use Vexa\{Auth, Store};
use function Vexa\{e, str_limit};

// Kurulum bir kez yapılır. Kurulduktan sonra bu sayfa hiçbir şey değiştirmez.
if (Store::exists('config')) {
    header('Location: ./');
    exit;
}

date_default_timezone_set('Europe/Istanbul');
Auth::start();
$csrf = Auth::csrf();

$checks = [
    ['PHP 8.2 veya üstü', version_compare(PHP_VERSION, '8.2.0', '>='), 'Kurulu: ' . PHP_VERSION, true],
    ['cURL eklentisi (yapay zekâ bağlantısı)', function_exists('curl_init'), '', true],
    ['JSON eklentisi', function_exists('json_encode'), '', true],
    ['mbstring eklentisi (Türkçe karakterler)', function_exists('mb_strlen'), '', true],
    ['Klasöre yazma izni', is_writable(__DIR__) || is_writable(VEXA_DATA), 'data klasörü oluşturulabilmeli', true],
    ['zip eklentisi (uygulama içinden güncelleme)', class_exists(ZipArchive::class), 'Yoksa güncellemeyi FTP ile yaparsın', false],
    ['HTTPS bağlantısı (telefona uygulama olarak ekleme)', Vexa\is_https(), 'SSL olmadan ana ekrana uygulama olarak eklenemez', false],
];
$blocking = array_filter($checks, static fn($c) => $c[3] && !$c[1]);

$error = '';
$name = 'Sahip';
$tz = 'Europe/Istanbul';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$blocking) {
    $name = str_limit((string)($_POST['name'] ?? ''), 40) ?: 'Sahip';
    $tz = (string)($_POST['timezone'] ?? 'Europe/Istanbul');
    $p1 = (string)($_POST['password'] ?? '');
    $p2 = (string)($_POST['password2'] ?? '');
    if (!Auth::checkCsrf($_POST['csrf'] ?? null)) {
        $error = 'Sayfanın süresi dolmuş, yenileyip tekrar dene.';
    } elseif (mb_strlen($p1) < 6) {
        $error = 'Şifre en az 6 karakter olmalı.';
    } elseif ($p1 !== $p2) {
        $error = 'Şifreler aynı değil.';
    } elseif (!in_array($tz, DateTimeZone::listIdentifiers(), true)) {
        $error = 'Geçersiz saat dilimi.';
    } else {
        try {
            Store::ensureDir();
            foreach (['items', 'habits', 'habit_logs', 'memory', 'messages'] as $c) {
                if (!Store::exists($c)) {
                    Store::write($c, []);
                }
            }
            // config en son yazılır: varlığı "kurulum tamam" demektir.
            Store::write('config', [
                'owner_name' => $name,
                'timezone' => $tz,
                'password_hash' => password_hash($p1, PASSWORD_DEFAULT),
                'remember' => [],
                'ai' => ['chain' => [], 'keys' => [], 'models' => []],
                'onboarding' => 'devam',
                'installed_at' => date('c'),
                'installed_version' => VEXA_VERSION,
                'schema' => 1, // yeni kurulum güncel biçimle başlar
            ]);
            date_default_timezone_set($tz);
            Auth::login($p1);
            header('Location: ./');
            exit;
        } catch (Throwable $e) {
            $error = 'Kurulum tamamlanamadı: ' . $e->getMessage();
        }
    }
}
?><!doctype html>
<html lang="tr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#14161c">
<title>Vexa Asistan · Kurulum</title>
<link rel="icon" type="image/svg+xml" href="assets/icons/logo.svg">
<link rel="stylesheet" href="assets/app.css?v=<?= rawurlencode(VEXA_VERSION) ?>">
</head>
<body>
<main class="install">
  <div class="install-card">
    <header class="install-head">
      <img src="assets/icons/logo.svg" alt="" width="56" height="56">
      <div>
        <h1>Vexa Asistan kurulumu</h1>
        <p class="muted">Sürüm <?= e(VEXA_VERSION) ?></p>
      </div>
    </header>

    <h2>1. Sunucu kontrolü</h2>
    <ul class="checks">
      <?php foreach ($checks as [$label, $ok, $note, $required]): ?>
        <li class="<?= $ok ? 'ok' : ($required ? 'bad' : 'warn') ?>">
          <span class="mark"><?= $ok ? '✓' : ($required ? '✕' : '!') ?></span>
          <span><?= e($label) ?><?php if ($note !== '' && (!$ok || str_starts_with($note, 'Kurulu'))): ?><small><?= e($note) ?></small><?php endif; ?></span>
        </li>
      <?php endforeach; ?>
    </ul>

    <?php if ($blocking): ?>
      <p class="error">Kırmızı işaretli eksikler giderilmeden kurulum yapılamaz. Hosting panelinden (cPanel &gt; PHP Seçici) PHP sürümünü ve eklentileri ayarlayıp bu sayfayı yenile.</p>
    <?php else: ?>
      <h2>2. Bilgilerin</h2>
      <form method="post" class="form" autocomplete="off">
        <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
        <label>Sana nasıl hitap etsin?
          <input type="text" name="name" value="<?= e($name) ?>" maxlength="40" required>
        </label>
        <label>Şifre (en az 6 karakter)
          <input type="password" name="password" autocomplete="new-password" minlength="6" required>
        </label>
        <label>Şifre tekrar
          <input type="password" name="password2" autocomplete="new-password" minlength="6" required>
        </label>
        <label>Saat dilimi
          <select name="timezone">
            <?php foreach (DateTimeZone::listIdentifiers() as $z): ?>
              <option value="<?= e($z) ?>"<?= $z === $tz ? ' selected' : '' ?>><?= e($z) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <?php if ($error !== ''): ?><p class="error" role="alert"><?= e($error) ?></p><?php endif; ?>
        <button type="submit" class="btn primary">Kurulumu tamamla</button>
        <p class="muted small">Veriler sunucundaki <code>data</code> klasöründe tutulur. Veritabanı gerekmez.</p>
      </form>
    <?php endif; ?>
  </div>
</main>
</body>
</html>
