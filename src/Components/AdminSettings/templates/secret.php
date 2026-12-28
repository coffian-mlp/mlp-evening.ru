<div class="password-wrapper">
    <input type="password" name="<?= $secret ?>" autocomplete="new-password" class="form-input" placeholder="Оставь пустым, чтобы не менять">
    <button type="button" class="password-toggle-btn">👁️</button>
</div>
<?php $configured = (string)$config->getOption($secret, '') !== ''; ?>
<small data-secret="<?= $secret ?>">
    <span><?= $configured ? 'задан' : 'не задан' ?></span>
    <label<?= $configured ? '' : ' hidden' ?>><input type="checkbox" name="clear_<?= $secret ?>" value="1"> Удалить</label>
</small>
