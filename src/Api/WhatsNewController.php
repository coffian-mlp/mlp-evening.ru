<?php

namespace Api;

use Domain\WhatsNewManager;
use DomainException;
use InvalidArgumentException;

/** The API router checks the session, administrator role and CSRF token before dispatch. */
final class WhatsNewController
{
    public static function save(): void
    {
        try {
            $id = self::integer('id', 0);
            $revision = self::integer('revision', $id === 0 ? 0 : 1);
            if ($id === 0 && $revision !== 0) {
                throw new InvalidArgumentException('Некорректная версия новой справки.');
            }
            $id = (new WhatsNewManager())->save($_POST, $id, $revision);
        } catch (InvalidArgumentException | DomainException $e) {
            self::reject($e);
        }
        Response::ok('Справка сохранена.', ['id' => $id]);
    }

    public static function publish(): void
    {
        try {
            $id = self::integer('id', 1);
            $revision = self::integer('revision', 1);
            $published = $_POST['published'] ?? null;
            if (!in_array($published, ['0', '1'], true)) {
                throw new InvalidArgumentException('Выбери действие с публикацией.');
            }
            (new WhatsNewManager())->setPublished($id, $revision, $published === '1');
        } catch (InvalidArgumentException | DomainException $e) {
            self::reject($e);
        }
        Response::ok($published === '1' ? 'Справка опубликована.' : 'Справка снята с публикации.', ['id' => $id]);
    }

    public static function announce(): void
    {
        try {
            $id = self::integer('id', 1);
            $revision = self::integer('revision', 1);
            $state = \LLM\WhatsNewAnnouncement::enqueue($id, $revision, \Domain\Auth::userId(), new \LLM\LLMManager());
        } catch (InvalidArgumentException | DomainException $e) {
            self::reject($e);
        }
        Response::ok($state === 'sent' ? 'Анонс уже отправлен.' : 'Анонс в очереди.', ['id' => $id, 'state' => $state]);
    }

    public static function import(): void
    {
        $added = (new WhatsNewManager())->importDrafts();
        Response::ok('Черновики загружены.', ['added' => $added]);
    }

    private static function integer(string $name, int $minimum): int
    {
        $value = filter_var($_POST[$name] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => $minimum]]);
        if ($value === false) {
            throw new InvalidArgumentException('Некорректный номер или версия справки.');
        }
        return $value;
    }

    private static function reject(InvalidArgumentException | DomainException $e): never
    {
        http_response_code($e->getCode() === 409 ? 409 : 422);
        Response::fail($e->getMessage());
    }
}
