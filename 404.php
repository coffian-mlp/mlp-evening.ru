<?php
require_once __DIR__ . '/init.php';

http_response_code(404);
$app = \Core\Application::getInstance();
$app->setTitle('404 - Страница не найдена');

$bodyClass = 'error-page';
require_once __DIR__ . '/src/templates/header.php';
?>

<div class="error-container">
    <div class="error-content">
        <img src="/assets/img/404.png" alt="Derpy Hooves 404" class="error-image">
        <h1 class="logo-font">Упс! Страница потерялась...</h1>
        <p>Похоже, Дерпи случайно уронила это письмо где-то по дороге.</p>
        <p>Не расстраивайся! Давай лучше посмотрим что-нибудь интересное?</p>
        <a href="/" class="btn-return">Вернуться в библиотеку</a>
    </div>
</div>

<?php require_once __DIR__ . '/src/templates/footer.php'; ?>

