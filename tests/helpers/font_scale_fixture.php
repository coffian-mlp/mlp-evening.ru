<?php
if(PHP_SAPI!=='cli'||!is_file('/.dockerenv')||!is_file(dirname(__DIR__,2).'/.mlp487-owned'))exit(2);
require dirname(__DIR__,2).'/autoload.php';
$db=Infra\Database::getInstance()->getConnection();
$users=new Domain\UserManager();$chat=new Domain\ChatManager();$config=Infra\ConfigManager::getInstance();
$config->setOption('ai_enabled',0);
$config->setOption('stream_source','self_hosted');$config->setOption('polls_create_role','moderator');
$uid=$users->createUser('synthetic487','Synthetic487!OnlyLocal','user','СинтетическийДлинныйНикнеймДляПроверкиРаскладки');
$aid=$users->createUser('synthetic487admin','Synthetic487!OnlyLocal','admin','Synthetic Admin');
$users->setUserOption($uid,'chat_color','#C2135B');
Domain\Privacy::setAccountConsent($uid,true);Domain\Privacy::setAccountConsent($aid,true);
$chat->addMessage($uid,'СинтетическийДлинныйНикнеймДляПроверкиРаскладки','Проверяем переносы длинного сообщения, эмодзи 🦄 🌟 💜 и читаемость интерфейса при разных настройках.',[],true);
$q=$chat->addMessage($uid,'СинтетическийДлинныйНикнеймДляПроверкиРаскладки','Ссылка https://example.invalid/very-long-path-for-responsive-interface-check',[],true);
$chat->addMessage($uid,'СинтетическийДлинныйНикнеймДляПроверкиРаскладки',"> Цитата для проверки увеличенного текста\nОтвет на цитату и перенос нескольких строк.",[$q],true);
$chat->addMessage($uid,'СинтетическийДлинныйНикнеймДляПроверкиРаскладки','![Синтетическое изображение](/assets/img/synthetic487.svg)',[],true);
$p=new Domain\PollManager();$pid=$p->create($uid,'Какой размер текста удобнее для просмотра на этом экране?',['Обычный размер интерфейса','Увеличенный текст и длинный вариант ответа','Крупный текст 🦄']);
$mid=$chat->addMessage($uid,'СинтетическийДлинныйНикнеймДляПроверкиРаскладки','[[poll:'.$pid.']]',[],true);$p->attachMessage($pid,$mid);
$db->query("INSERT INTO events(title,description,start_time,duration_minutes,is_recurring,recurrence_rule) VALUES('Длинное синтетическое название события для проверки переноса','Синтетическое описание события. Проверка масштаба текста.',UTC_DATE()+INTERVAL 12 HOUR,120,1,'weekly')");
echo 'Synthetic fixture ready: user, admin, five messages, image, quote, poll, schedule'.PHP_EOL;
$db->query("INSERT INTO sticker_packs(code,name,author_name) VALUES('synthetic487','Синтетический набор','Тестовый автор')");$id=$db->insert_id;
$sm=new Domain\StickerManager();for($i=1;$i<=16;$i++)$sm->addSticker('synthetic487_'.$i,'/assets/img/synthetic487.svg',$id);
echo "Synthetic sticker pack: 16 items\n";

file_put_contents(dirname(__DIR__,2).'/assets/img/synthetic487.svg', '<svg xmlns="http://www.w3.org/2000/svg" width="480" height="180"><rect width="480" height="180" fill="#463064"/><circle cx="100" cy="90" r="60" fill="#b895dc"/><path d="M200 140L300 30L400 140Z" fill="#dfc983"/></svg>');
