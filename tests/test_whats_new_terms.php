<?php
require_once __DIR__.'/integration_helpers.php';

use Domain\WhatsNewManager;

check(WhatsNewManager::requiredTerms('Текст без названий и "обычные кавычки".') === [], 'извлекаются только ёлочки');
check(WhatsNewManager::requiredTerms('Нажми «Меню», затем « Ctrl + Enter ». Ещё раз «Меню» и «меню».')
    === ['Меню', 'Ctrl + Enter', 'меню'], 'порядок, точный регистр и удаление дублей');
check(WhatsNewManager::requiredTerms("«» «  » «не закрыто\n«Кнопка»") === ['Кнопка'], 'пустые и незакрытые фрагменты');
check(WhatsNewManager::requiredTerms('Сочетания «1» и «🎬 Телевизор», затем «1».')
    === ['1', '🎬 Телевизор'], 'цифры остаются строками, Unicode сохраняется');
it_done();
