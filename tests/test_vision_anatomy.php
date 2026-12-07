<?php
namespace Infra {
    class ConfigManager {
        public static array $options = [
            'ai_vision_provider' => 'routerai', 'ai_routerai_key' => 'fixture-only',
            'ai_vision_model' => 'description-fixture', 'ai_debug_log' => 0, 'ai_send_images' => 0,
        ];
        public static function getInstance(): self { return new self(); }
        public function getOption($key, $default = null) { return self::$options[$key] ?? $default; }
    }
}
namespace Domain {
    class LlmUsage {
        public static array $rows = [];
        public static function record(array $row): void { self::$rows[] = $row; }
    }
}
namespace {
use Core\FileCache;
use LLM\RequestDeadline;
require_once __DIR__ . '/../autoload.php';
require_once __DIR__ . '/helpers/addressed_reply_transport.php';
use Tests\AddressedTransport;
use Domain\LlmUsage;
use LLM\VisionDescriber;

$fail = 0;
function check($condition, $label) {
    global $fail;
    echo ($condition ? '[OK] ' : '[FAIL] ') . $label . "\n";
    if (!$condition) $fail++;
}

$dir = sys_get_temp_dir() . '/vision-anatomy-' . bin2hex(random_bytes(6));
$cache = new FileCache('', $dir);
$url = 'https://example.invalid/drawing.png';
$unknown = ['gross' => false, 'issues' => [], 'checked' => false];
$clean = ['gross' => false, 'issues' => [], 'checked' => true];
$defect = ['gross' => true, 'issues' => ['лишнее копыто'], 'checked' => true];
$calls = 0;
try {
    if (!method_exists(VisionDescriber::class, 'checkAnatomy')) {
        check(false, 'проверка B3 доступна вызывающему коду');
    } else {
        $model = function ($image, $prompt) use (&$calls, $url) {
            $calls++;
            check($image === $url && str_contains($prompt, 'Механическая кисть допустима'), 'проверяемый рисунок и промпт B3 переданы модели');
            return '{"issues":["лишнее копыто"],"gross":true}';
        };
        $cache->set(md5($url) . '_anatomy_b3', $clean);
        $cache->set(md5($url), ['d' => 'старое описание']);
        check(VisionDescriber::checkAnatomy($url, $model, $cache) === $defect, 'верный JSON сохраняет причину дефекта');
        check(VisionDescriber::checkAnatomy($url, $model, $cache) === $defect && $calls === 2, 'повторное чтение результата без вызова модели');
        check(VisionDescriber::describe($url, $model, $cache) === 'старое описание' && $calls === 2, 'описание старого формата остаётся в кеше');
        $bad = [
            'ограждение Markdown' => "```json\n{\"gross\":false,\"issues\":[]}\n```",
            'лишнее поле' => '{"gross":false,"issues":[],"extra":1}',
            'отсутствует issues' => '{"gross":false}', 'число вместо bool' => '{"gross":1,"issues":["!"]}',
            'объект вместо списка' => '{"gross":true,"issues":{"0":"!"}}',
            'пустой объект вместо списка' => '{"gross":false,"issues":{}}',
            'пустая причина' => '{"gross":true,"issues":["  "]}', 'нестроковая причина' => '{"gross":true,"issues":[1]}',
            'нет причины при gross' => '{"gross":true,"issues":[]}', 'причина при false' => '{"gross":false,"issues":["!"]}',
        ];
        foreach ($bad as $label => $reply) {
            check(VisionDescriber::checkAnatomy($url . '?invalid', fn() => $reply, $cache) === $unknown, $label . ' — воздержание');
        }
        check(VisionDescriber::checkAnatomy($url . '?invalid', fn() => '{"gross":false,"issues":[]}', $cache) === $clean, 'воздержание допускает повторный вызов');
        $explode = function () { throw new \RuntimeException('fixture'); };
        check(VisionDescriber::checkAnatomy($url . '?invalid', $explode, $cache) === $clean, 'корректный отрицательный результат закеширован');
        check(VisionDescriber::checkAnatomy($url . '?failure', $explode, $cache) === $unknown, 'сбой транспорта отличается от проверенного рисунка');
        $before = $calls;
        check(VisionDescriber::checkAnatomy('/docs/private/closed.png', $model, $cache) === $unknown
            && VisionDescriber::checkAnatomy($url, $model, $cache, 'fixture-storyboard', 4) === $unknown
            && RequestDeadline::within(1, fn() => VisionDescriber::checkAnatomy($url . '?timeout', $model, $cache)) === $unknown
            && $calls === $before, 'закрытый путь, раскадровка и исчерпанный дедлайн исключены до запроса');

        $good = '{"gross":false,"issues":[]}';
        $badPony = '{"gross":true,"issues":["лишнее копыто"]}';
        $again = '{"gross":true,"issues":["пятая нога"]}';
        $default = 'google/gemini-3.8-flash';
        $check = static function ($suffix, $steps) use ($cache, $url) {
            AddressedTransport::reset($steps);
            return AddressedTransport::run(fn() => VisionDescriber::checkAnatomy($url . $suffix, null, $cache));
        };

        $actual = $check('?routing', [['text' => $badPony], ['text' => $again]]);
        $callsHttp = AddressedTransport::$calls;
        check($actual === ['gross' => true, 'issues' => ['пятая нога'], 'checked' => true]
            && count($callsHttp) === 2, 'два true подтверждают дефект и сохраняют замечание последнего просмотра');
        check(count($callsHttp) === 2 && $callsHttp[0]['payload'] === $callsHttp[1]['payload']
            && $callsHttp[0]['model'] === $default && ($callsHttp[0]['payload']['reasoning']['effort'] ?? '') === 'low'
            && $callsHttp[0]['payload']['max_tokens'] === 1536, 'подтверждение независимо повторяет тот же payload Gemini 3.8 Flash с reasoning low');
        check(array_column(LlmUsage::$rows, 'model') === [$default, $default] && array_column(LlmUsage::$rows, 'task') === ['vision', 'vision'],
            'каждый из двух HTTP-вызовов измерен в llm_usage');
        $check('?routing', []);
        check(!AddressedTransport::$calls && count(LlmUsage::$rows) === 2, 'подтверждённый кеш обходится без дополнительного HTTP и учёта');

        \Infra\ConfigManager::$options['ai_vision_check_model'] = 'anatomy-fixture';
        \Infra\ConfigManager::$options['ai_routerai_reasoning_effort'] = 'high';
        \Infra\ConfigManager::$options['ai_max_tokens'] = 1200;
        check($check('?routing', [['text' => $good]]) === $clean && count(AddressedTransport::$calls) === 1
            && AddressedTransport::$calls[0]['model'] === 'anatomy-fixture'
            && (AddressedTransport::$calls[0]['payload']['reasoning']['effort'] ?? '') === 'high'
            && AddressedTransport::$calls[0]['payload']['max_tokens'] === 1200,
            'смена модели обходит прежний кеш, использует её настройки, false обходится одним HTTP');
        \Infra\ConfigManager::$options['ai_vision_check_model'] = '';
        check($check('?blank', [['text' => $good]]) === $clean && AddressedTransport::$calls[0]['model'] === $default,
            'пустая настройка возвращает модель 3.8 Flash');

        $logFile = $dir . '/anatomy.log';
        $oldLog = ini_set('error_log', $logFile);
        try {
            check($check('?disagree', [['text' => $badPony], ['text' => $good]]) === $clean && count(AddressedTransport::$calls) === 2,
                'true → false даёт проверенный отрицательный результат без причин');
            check($check('?disagree', []) === $clean && !AddressedTransport::$calls, 'разногласие закешировано');
            foreach (['invalid' => ['text' => 'INVALID_SENTINEL'], 'failure' => ['error' => true]] as $suffix => $step) {
                check($check('?' . $suffix . '-second', [['text' => $badPony], $step]) === $clean
                    && count(AddressedTransport::$calls) === 2, "true → $suffix даёт отрицательный итог для текущего выбора");
                check($check('?' . $suffix . '-second', [['text' => $good]]) === $clean && count(AddressedTransport::$calls) === 1,
                    'после неудавшегося подтверждения можно проверить снова');
            }
            AddressedTransport::reset([['text' => $badPony, 'seconds' => 4]]);
            $late = AddressedTransport::run(fn() => RequestDeadline::within(1004,
                fn() => VisionDescriber::checkAnatomy($url . '?expired-second', null, $cache)));
            check($late === $clean && count(AddressedTransport::$calls) === 1,
                'если время исчерпано после первого true, текущий результат отрицательный без второго запроса');
            check($check('?expired-second', [['text' => $good]]) === $clean && count(AddressedTransport::$calls) === 1,
                'истечение времени подтверждения не заполняет кеш');
            $logged = (string)@file_get_contents($logFile);
            check(substr_count($logged, 'anatomy unconfirmed') === 4 && !str_contains($logged, $url)
                && !str_contains($logged, 'SENTINEL') && !str_contains($logged, 'лишнее копыто'),
                'отрицание, невалидный ответ, ошибка провайдера и дедлайн отмечены без данных картинки');
        } finally {
            ini_set('error_log', $oldLog);
        }

        AddressedTransport::reset([['text' => $badPony, 'seconds' => 10], ['text' => $again, 'seconds' => 10]]);
        $note = AddressedTransport::run(fn() => RequestDeadline::within(1029,
            fn() => VisionDescriber::chatAnatomyNote($url . '?chat-time', null, 0, $cache)));
        check($note === 'Ошибки: пятая нога' && count(AddressedTransport::$calls) === 2
            && AddressedTransport::$now === 1020.0 && AddressedTransport::$calls[1]['timeout'] <= 11,
            'две длительные проверки укладываются в общий дедлайн чата с резервом восьми секунд');
    }
} finally {
    foreach (glob($dir . '/*') ?: [] as $file) unlink($file);
    if (is_dir($dir)) rmdir($dir);
}
echo $fail ? "FAIL: $fail\n" : "ALL PASS\n";
exit($fail ? 1 : 0);
}
