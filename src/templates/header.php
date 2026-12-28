<?php
use Domain\Auth;
use Domain\UserManager;
// src/templates/header.php
global $app;
$winter = ($bodyClass ?? '') !== 'dashboard-layout'
    && basename($_SERVER['SCRIPT_NAME'] ?? '') !== 'chat_popup.php'
    && \Domain\SiteAppearance::isWinter(new DateTimeImmutable(), $_GET['winter'] ?? null, Auth::isAdmin());
$themeAssets = \Domain\SiteAppearance::assets($winter);
?>
<!DOCTYPE html>
<html lang="ru" data-theme="luna">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $app->getTitle() ?></title>
    <link rel="icon" href="/favicon.png?v=<?= $app->assetVersion('/favicon.png') ?>">
    <link rel="manifest" href="/manifest.json?v=mlp414">
    <meta name="theme-color" content="#2b1f43">
    <script src="/assets/js/theme.js?v=<?= $app->assetVersion('/assets/js/theme.js') ?>"></script>
    <?php if ($winter): ?>
        <link rel="stylesheet" href="/assets/css/snow.css?v=<?= $app->assetVersion('/assets/css/snow.css') ?>">
        <script defer src="/assets/js/snow.js?v=<?= $app->assetVersion('/assets/js/snow.js') ?>"></script>
    <?php endif; ?>
    <style>
        :root {
            --background-luna: url(<?= json_encode($themeAssets['theme_luna_background'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?>);
            --background-celestia: url(<?= json_encode($themeAssets['theme_celestia_background'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?>);
        }
    </style>
    <!-- iOS: standalone-режим и иконка на домашний экран (MLP-261) -->
    <link rel="apple-touch-icon" href="/assets/img/apple-touch-icon.png?v=<?= $app->assetVersion('/assets/img/apple-touch-icon.png') ?>">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="apple-mobile-web-app-title" content="MLP Evening">
    
    <!-- SEO & Social Media (Open Graph) -->
    <meta name="description" content="MLP-Evening - Поняшный вечерок. Стримы My Little Pony и ламповое общение.">
    <meta name="keywords" content="mlp, my little pony, stream, стрим, пони, поняшный вечерок">
    
    <meta property="og:title" content="<?= $app->getTitle() ?>">
    <meta property="og:description" content="Заходи на огонек! Стримы любимых серий My Little Pony, ламповый чат и магия дружбы.">
    <meta property="og:image" content="https://mlp-evening.ru/assets/img/logo.png">
    <meta property="og:url" content="https://mlp-evening.ru">
    <meta property="og:type" content="website">
    <meta property="og:locale" content="ru_RU">
    
    <!-- Fonts: Local Philosopher & Open Sans -->
    <link rel="stylesheet" href="/assets/css/fonts.css?v=<?= $app->assetVersion('/assets/css/fonts.css') ?>">

    <link rel="stylesheet" href="/assets/css/main.css?v=<?= $app->assetVersion('/assets/css/main.css') ?>">
    
    <link rel="stylesheet" href="/assets/css/stream-status.css?v=<?= $app->assetVersion('/assets/css/stream-status.css') ?>">

    <!-- Application Assets (Component CSS) -->
    <?php $app->showHead(); ?>
    <link rel="stylesheet" href="/assets/css/themes.css?v=<?= $app->assetVersion('/assets/css/themes.css') ?>">
    
        <meta name="csrf-token" content="<?= Auth::generateCsrfToken() ?>">

    <!-- jQuery (Local) -->
    <script src="/assets/js/jquery.min.js"></script>
    
    <script>
        // Pass PHP session data to JS
        window.currentUserId = <?= isset($_SESSION['user_id']) ? $_SESSION['user_id'] : 'null' ?>;
        window.currentUserRole = "<?= isset($_SESSION['role']) ? $_SESSION['role'] : '' ?>";
        // CSRF-токен глобально (L4/MLP-229): нужен формам дашборда (события и т.п.)
        window.csrfToken = <?= json_encode(Auth::generateCsrfToken()) ?>;
        window.privacyChoices = <?= json_encode(\Domain\Privacy::choices()) ?>;
        // Pass server time (seconds) to calculate clock skew
        window.serverTime = <?= time() ?>;
        
        <?php 
        // Pass User Options if logged in
        if (isset($_SESSION['user_id'])) {
            $uMgr = new UserManager();
            $uOpts = $uMgr->getUserOptions($_SESSION['user_id']);
            echo "window.userOptions = " . json_encode($uOpts) . ";\n";
            echo "window.currentUserFont = " . json_encode($uOpts['font_preference'] ?? 'open_sans') . ";\n";
            echo "window.currentUserFontScale = " . json_encode($uOpts['font_scale'] ?? 100) . ";\n";
        }
        ?>
        // Match the profile before the header and the player enter layout.
        window.applyFontScale = function (scale) {
            scale = Math.min(Math.max(parseInt(scale, 10) || 100, 50), 150);
            const root = document.documentElement;
            root.style.fontSize = scale + '%';
            root.style.setProperty('--font-scale', scale / 100);
            root.classList.toggle('font-scaled-up', scale > 100);
        };
        if (window.currentUserFontScale) window.applyFontScale(window.currentUserFontScale);
    </script>
</head>
<body class="<?= $bodyClass ?? '' ?>">

<?php if (isset($showPageHeader) && $showPageHeader): ?>
    <header class="main-header">
        <div class="header-content">
            <div class="logo-area">
                <a href="/" title="MLP-evening.ru - Поняшный вечерок">
                    <?php require __DIR__ . '/site-logo.php'; ?>
                </a>
            </div>

            <?php $app->includeComponent('SiteMenu', 'header'); // MLP-259 ?>
            <?php require __DIR__ . '/theme-switch.php'; ?>

            <?php if (isset($_SESSION['user_id'])): ?>
                <div class="user-area">
                    <span class="username">Привет, <?= htmlspecialchars($_SESSION['username']) ?>! 👋</span>
                    <form data-logout method="post" action="/api.php" style="margin: 0;">
                        <input type="hidden" name="action" value="logout">
                        <button type="submit" class="btn-logout">🚪 Выйти</button>
                    </form>
                </div>
            <?php endif; ?>
        </div>
    </header>
<?php endif; ?>
