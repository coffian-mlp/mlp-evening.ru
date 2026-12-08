<?php /** Theme assets are resolved once by header.php. */ ?>
<span class="site-logo">
    <?php foreach (['luna', 'celestia'] as $theme):
        $url = $themeAssets['theme_' . $theme . '_logo'];
        $stock = $url === "/assets/img/themes/{$theme}-logo.webp";
    ?>
    <img src="<?= htmlspecialchars($url, ENT_QUOTES, 'UTF-8') ?>" class="logo theme-logo-<?= $theme ?>" alt="MLP Evening"
         width="<?= $stock ? 1200 : 600 ?>" height="<?= $stock ? 462 : 225 ?>"<?= $stock ? '' : ' data-custom-logo' ?>>
    <?php endforeach; ?>
</span>
