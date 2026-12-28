<?php
require_once __DIR__ . '/../autoload.php';

use Domain\UserMention;
use LLM\CommandMentionContext;
use LLM\ModerationCommand;

$total = $failed = 0;
function verify546(bool $ok, string $label): void {
    global $total, $failed;
    $total++;
    if (!$ok) $failed++;
    echo ($ok ? '[OK] ' : '[FAIL] ') . $label . "\n";
}

$cases = [
    'Пшеница'=>'Пшеницы Пшенице Пшеницу Пшеницей Пшенице',
    'Астра'=>'Астры Астре Астру Астрой Астре',
    'Клод'=>'Клода Клоду Клода Клодом Клоде',
    'Назар'=>'Назара Назару Назара Назаром Назаре',
    'Пулеметчик'=>'Пулеметчика Пулеметчику Пулеметчика Пулеметчиком Пулеметчике',
    'Маша'=>'Маши Маше Машу Машей Маше',
    'Соня'=>'Сони Соне Соню Соней Соне',
    'Мария'=>'Марии Марии Марию Марией Марии',
    'Сергей'=>'Сергея Сергею Сергея Сергеем Сергее',
    'Дмитрий'=>'Дмитрия Дмитрию Дмитрия Дмитрием Дмитрии',
    'Игорь'=>'Игоря Игорю Игоря Игорем Игоре',
    'Ночь'=>'Ночи Ночи Ночь Ночью Ночи',
    'CoFFian'=>'CoFFianа CoFFianу CoFFianа CoFFianом CoFFianе',
    'Darbel'=>"Darbel’а Darbel'у Darbel’а Darbel’ом Darbel’е",
];
$users = [];
foreach ($cases as $name => $forms) {
    $id = count($users)+1;
    $users[] = ['id'=>$id, 'login'=>$id===4 ? $name : "user_$id", 'nickname'=>$id===4 ? '' : $name];
}
foreach ($cases as $name => $forms) {
    foreach (explode(' ', "$name $forms") as $form) {
        $hits = UserMention::matches("для @$form!", $users);
        verify546(count($hits)===1 && $hits[0]['name']===$name && $hits[0]['raw']==="@$form"
            && ($hits[0]['declined'] ?? null)===($form!==$name), $form);
    }
}
foreach (['Пшеницу','@Клодия','@Назаров','@Пшеничный','почта@клоду.рф','@@Клоду',"почта\u{200B}@Клоду.рф",'@Darbel’а2','<code>@Клоду</code>','<a href="/">@Клоду</a>','@Клоду-ещё',
    '`@Клоду`','```@Клоду```','[текст](https://host/?x=@Клоду)','https://host/?q=@Пшеницу'] as $literal) {
    verify546(!UserMention::matches($literal,$users), $literal);
}
$other = ['id'=>99,'login'=>'Ли','nickname'=>'Клода'];
verify546(!UserMention::matches('@Лию',[$other]), 'short name');
verify546(!UserMention::matches('@Клоду',[...$users,$other]), 'ambiguous form');
$hit = UserMention::matches('@Клода',[...$users,$other])[0];
verify546($hit['user']['id']===99 && !$hit['declined'], 'exact beats declined');
$raw = "@пШе\u{200B}Ницу";
$hit = UserMention::matches("для $raw.",$users)[0] ?? [];
verify546(($hit['offset']??null)===strlen('для ') && $hit['raw']===$raw && $hit['user']['id']===1, 'format character and byte offset');
verify546(UserMention::render("&lt;b&gt; $raw <code>@Клоду</code> <a>@Астре</a>",$users)
    === '&lt;b&gt; <span class="md-mention" data-mention-user-id="1">'.$raw.'</span> <code>@Клоду</code> <a>@Астре</a>', 'render preserves spelling and escapes');
verify546(UserMention::addressMentions('от @user_1 для @Пшеницы', $users)==='от @Пшеница для @Пшеницы','keep inflection');
$login = [['id'=>1,'login'=>'Клод','nickname'=>'Астра']];
verify546(UserMention::addressMentions('От @Клода для @Клод', $login)==='От @Клода для @Астра', 'declined login stays literal');
$duplicate = ['id'=>100,'login'=>'Клода','nickname'=>''];
verify546(!UserMention::matches('@Клода',[...$users,$other,$duplicate]), 'ambiguous exact blocks form');
verify546(UserMention::matches("@Клода",[$other,...$users])[0]['user']['id']===99, 'priority independent of order');
verify546(UserMention::render('@Darbel&#039;у &amp;', $users) === '<span class="md-mention" data-mention-user-id="14">@Darbel&#039;у</span> &amp;', 'apostrophe escaped once');
$resolve = fn($name)=>CommandMentionContext::resolve("/нарисуй @$name в коробке",fn()=>null,$users);
verify546(array_column($resolve('Пшеницу'),'id')===[1] && $resolve('Пшеницу')===$resolve('Пшеница'), 'drawing subject');
verify546(ModerationCommand::parseArgs('@Пшеницу 30м')['target']==='Пшеницу','moderation keeps literal target');
echo $failed ? "FAIL: $failed/$total\n" : "ALL PASS ($total)\n";
exit((int)($failed>0));
