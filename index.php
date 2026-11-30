<?php
declare(strict_types=1);

require __DIR__ . '/app/bootstrap.php';

use Vexa\{Api, Auth, Context, Migrator, Store};
use function Vexa\{boot, e};

if (!Store::exists('config')) {
    header('Location: install.php');
    exit;
}
boot();
Migrator::run();
Auth::start();

if (isset($_GET['api'])) {
    Api::handle((string)$_GET['api']);
}

$logged = Auth::check();
$csrf = Auth::csrf();
$v = rawurlencode(VEXA_VERSION);
header('Cache-Control: no-store');
?><!doctype html>
<html lang="tr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#14161c">
<meta name="csrf" content="<?= e($csrf) ?>">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
<meta name="apple-mobile-web-app-title" content="Vexa">
<title>Vexa Asistan</title>
<link rel="manifest" href="manifest.webmanifest">
<link rel="icon" type="image/svg+xml" href="assets/icons/logo.svg">
<link rel="icon" type="image/png" sizes="32x32" href="assets/icons/favicon-32.png">
<link rel="apple-touch-icon" href="assets/icons/apple-touch-icon.png">
<link rel="stylesheet" href="assets/app.css?v=<?= $v ?>">
</head>
<body>
<?php if (!$logged): ?>
<main class="login">
  <form id="login-form" class="login-card" autocomplete="on">
    <img src="assets/icons/logo.svg" alt="" width="72" height="72">
    <h1>Vexa Asistan</h1>
    <input type="text" name="username" value="vexa" autocomplete="username" hidden>
    <input type="password" name="password" placeholder="Şifre" autocomplete="current-password" required autofocus>
    <button type="submit" class="btn primary">Giriş yap</button>
    <p class="error" id="login-error" role="alert"></p>
  </form>
</main>
<?php else: ?>
<div id="app" data-name="<?= e(Context::ownerName()) ?>" data-version="<?= e(VEXA_VERSION) ?>">
  <header class="topbar">
    <img src="assets/icons/logo.svg" alt="" width="28" height="28">
    <h1 id="view-title">Sohbet</h1>
  </header>
  <main id="view"></main>
  <nav class="tabbar">
    <button data-tab="chat" class="active"><svg viewBox="0 0 24 24"><path d="M4 5h16v11H8l-4 4z"/></svg><span>Sohbet</span></button>
    <button data-tab="plan"><svg viewBox="0 0 24 24"><rect x="4" y="5" width="16" height="15" rx="2"/><path d="M4 10h16M9 3v4M15 3v4"/></svg><span>Plan</span></button>
    <button data-tab="habits"><svg viewBox="0 0 24 24"><path d="M5 13l4 4L19 7"/></svg><span>Alışkanlık</span></button>
    <button data-tab="insta"><svg viewBox="0 0 24 24"><rect x="3.5" y="3.5" width="17" height="17" rx="5"/><circle cx="12" cy="12" r="4"/><circle cx="17.2" cy="6.8" r=".6"/></svg><span>Insta</span></button>
    <button data-tab="memory"><svg viewBox="0 0 24 24"><path d="M12 4a6 6 0 0 0-6 6c0 2 1 3 2 4v3h8v-3c1-1 2-2 2-4a6 6 0 0 0-6-6zM10 21h4"/></svg><span>Hafıza</span></button>
    <button data-tab="settings"><svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="3"/><path d="M12 2v3M12 19v3M2 12h3M19 12h3M4.9 4.9l2.1 2.1M17 17l2.1 2.1M4.9 19.1L7 17M17 7l2.1-2.1"/></svg><span>Ayarlar</span></button>
  </nav>
  <div id="sheet" class="sheet" hidden><div class="sheet-body" role="dialog" aria-modal="true"></div></div>
  <div id="toast" class="toast" hidden></div>
</div>
<?php endif; ?>
<script src="assets/app.js?v=<?= $v ?>"></script>
</body>
</html>
