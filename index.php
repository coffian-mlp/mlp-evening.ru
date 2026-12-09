<?php
$requestPath = explode('?', $_SERVER['REQUEST_URI'] ?? '/', 2)[0];
if ($requestPath !== '/' && $requestPath !== '/index.php') {
    require __DIR__ . '/404.php';
    return;
}

require_once __DIR__ . '/init.php';

$app->setTitle('MLP-evening.ru - Поняшный вечерок');
$bodyClass = 'player-layout';

require_once __DIR__ . '/src/templates/header.php';
?>

<div class="player-container">
    <script>
        // Set before parsing the columns. With scripting disabled the CSS layout is immediately available.
        if (document.fonts && window.ResizeObserver) {
            document.currentScript.parentElement.setAttribute('data-await-header', '');
        }
    </script>
    <div class="video-container">
        <div class="header">
            <?php $app->includeComponent('SiteMenu', 'stream'); // MLP-259/260: сенобургер + header-пункты справа от лого ?>
            <a title="MLP-evening.ru - Поняшный вечерок" href="/">
                <?php require __DIR__ . '/src/templates/site-logo.php'; ?>
            </a>
            <?php require __DIR__ . '/src/templates/theme-switch.php'; ?>
        </div>
        <div class="video-stage-slot">
            <?php $app->includeComponent('VideoPlayer'); ?>
        </div>
    </div>
    
    <?php
    // Подключаем компонент Чата
    $app->includeComponent('Chat', 'embedded', [
        'HEIGHT' => '100%',
        'mode' => 'local'
    ]);
    ?>
</div>
<script><?php readfile(__DIR__ . '/assets/js/player-columns.js'); ?></script>

<?php 
// Подключаем модальные окна (Auth & Profile)
$app->includeComponent('Auth');
$app->includeComponent('Profile');
?>

<?php require_once __DIR__ . '/src/templates/footer.php'; ?>
