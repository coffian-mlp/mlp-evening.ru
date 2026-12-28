<?php
namespace Domain;

use Infra\Database;

/** Complete known identities, longest alias first; unknown or ambiguous names are not guessed. */
final class UserMention {
    public static function normalize(string $name): string {
        return trim(preg_replace('/[\p{Cf}]/u', '', $name));
    }

    /** A nickname is an address only when no other identity owns that alias. */
    public static function addressName(array $user, array $directory): string {
        $nick = self::normalize((string)($user['nickname'] ?? ''));
        if ($nick !== '' && !preg_match('/[\r\n<>@]/u', $nick)) {
            $key = mb_strtolower($nick);
            foreach ($directory as $other) {
                if ((int)$other['id'] === (int)$user['id']) continue;
                foreach (['login', 'nickname'] as $field) {
                    if (mb_strtolower(self::normalize((string)($other[$field] ?? ''))) === $key) return (string)$user['login'];
                }
            }
            return $nick;
        }
        return (string)$user['login'];
    }

    /** Resolve queued or saved names by id at use time; guests keep their name. */
    public static function currentAddressName(int $userId, string $fallback = 'Гость'): string {
        if ($userId <= 0) return $fallback;
        $directory = (new UserManager())->mentionDirectory();
        foreach ($directory as $user) {
            if ((int)$user['id'] === $userId) return self::addressName($user, $directory);
        }
        return $fallback;
    }

    /** Canonicalize known mentions in bot output, without changing human messages. */
    public static function addressMentions(string $text, array $directory): string {
        foreach (array_reverse(self::matches($text, $directory)) as $match) {
            if ($match['declined']) continue;
            $text = substr_replace($text, '@' . self::addressName($match['user'], $directory), $match['offset'], strlen($match['raw']));
        }
        return $text;
    }

    private const START = '(?<![\p{L}\p{N}\p{Cf}_@/])\p{Cf}*\K@';
    private const LITERAL = '~(```[\s\S]*?(?:```|$)|`[^`\n]*`|!?\[[^\]\n]*\]\([^\n]*?\)|<(a|code|pre)\b[^>]*>[\s\S]*?</\2>|<[^>\n]*>|https?://[^\s<>]+)~iu';

    private static ?array $rows = null;
    private static int $loadedAt = 0;

    public static function invalidateDirectory(): void { self::$rows = null; }

    public static function directory(): array {
        if (self::$rows === null || time() - self::$loadedAt >= 2) {
            self::$rows = (new UserManager())->mentionDirectory();
            self::$loadedAt = time();
        }
        return self::$rows;
    }

    /** Regular singular forms only. Gender and stress are unknown for aliases. */
    private static function forms(string $key): array {
        if (preg_match('/^[a-z]{3,}$/D', $key)) {
            $forms = [];
            foreach (['', "'", '’'] as $join) {
                foreach (['а','у','ом','е'] as $ending) $forms[] = $key.$join.$ending;
            }
            return $forms;
        }
        if (!preg_match('/^[а-яё]{3,}$/uD', $key)) return [];
        $stem = mb_substr($key, 0, -1);
        $endings = match (mb_substr($key, -1)) {
            'а' => [preg_match('/[гкхжчшщ]$/u',$stem) ? 'и' : 'ы', 'е', 'у',
                    preg_match('/[жчшщц]$/u',$stem) ? 'ей' : 'ой'],
            'я' => ['и', str_ends_with($stem,'и') ? 'и' : 'е', 'ю', 'ей'],
            'й' => ['я','ю','ем',str_ends_with($stem,'и') ? 'и' : 'е'],
            'ь' => ['я','ю','ем','е','и','ью'],
            default => [],
        };
        if (preg_match('/[бвгджзклмнпрстфхцчшщ]$/u',$key)) {
            $stem = $key;
            $endings = ['а','у','ом','е'];
        }
        return array_map(static fn($ending) => $stem.$ending, $endings);
    }

    /** Reuse only the last directory, including its current names and ids. */
    private static function aliases(array $users): array {
        static $previous = null, $index = [];
        if ($previous === $users) return $index;
        $exact = $forms = $complex = [];
        foreach ($users as $user) {
            foreach ([$user['login'] ?? '', $user['nickname'] ?? ''] as $name) {
                $name = self::normalize((string)$name);
                if ($name === '' || preg_match('/[\r\n<>@]/u', $name)) continue;
                $key = mb_strtolower($name);
                self::register($exact, $key, $name, $user, false);
                foreach (self::forms($key) as $form) self::register($forms, $form, $name, $user, true);
                if (!preg_match('/^[\p{L}\p{N}_-]+$/uD', $name)) $complex[$key] = $name;
            }
        }
        uasort($complex, static fn($a,$b) => mb_strlen($b) <=> mb_strlen($a));
        $previous = $users;
        return $index = [$exact + $forms, $complex];
    }

    private static function register(array &$map, string $key, string $name, array $user, bool $declined): void {
        $map[$key] ??= ['name'=>$name, 'user'=>$user, 'declined'=>$declined, 'ambiguous'=>false];
        if ((int)$map[$key]['user']['id'] !== (int)$user['id']) $map[$key]['ambiguous'] = true;
    }

    public static function matches(string $text, array $users): array {
        if (!str_contains($text,'@')) return [];
        // Mask literal data without shifting byte offsets used by render and replacement.
        $text = preg_replace_callback(self::LITERAL, static fn($m) => str_repeat("\0",strlen($m[0])), $text);
        [$aliases, $complex] = self::aliases($users);
        $found = [];
        // Multi-word and punctuated aliases keep the original longest-first matching.
        foreach ($complex as $key => $name) {
            $letters = preg_split('//u', $name, -1, PREG_SPLIT_NO_EMPTY);
            $body = implode('[\p{Cf}]*', array_map(fn($letter)=>preg_quote($letter, '~'), $letters));
            $pattern = '~'.self::START.'\p{Cf}*'.$body.'[\p{Cf}]*(?![\p{L}\p{N}_-])~iu';
            preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE);
            foreach ($matches[0] as [$raw,$offset]) $found[$offset] ??= compact('raw','offset') + $aliases[$key];
        }
        $token = '[\p{L}\p{N}_\p{Cf}-]++(?:[\'’][а-яё\p{Cf}]++)?+';
        preg_match_all('~'.self::START.$token.'(?![\p{L}\p{N}_-])~iu', $text, $matches, PREG_OFFSET_CAPTURE);
        foreach ($matches[0] as [$raw,$offset]) {
            $key = mb_strtolower(self::normalize(substr($raw,1)));
            if (isset($aliases[$key])) $found[$offset] ??= compact('raw','offset') + $aliases[$key];
        }
        ksort($found);
        return array_values(array_filter($found, fn($match)=>!$match['ambiguous']));
    }

    public static function render(string $html, array $users): string {
        $parts = preg_split('/(<[^>]*>)/u', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
        $protected = 0;
        foreach ($parts as &$part) {
            if (str_starts_with($part,'<')) {
                if (preg_match('~^<(a|code|pre)\b~i',$part)) $protected++;
                elseif (preg_match('~^</(a|code|pre)>~i',$part)) $protected=max(0,$protected-1);
                continue;
            }
            if ($protected || !str_contains($part,'@')) continue;
            // Decode for matching, then escape each original text segment exactly once.
            $raw = html_entity_decode($part, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $out = ''; $cursor = 0;
            foreach (self::matches($raw,$users) as $match) {
                $out .= htmlspecialchars(substr($raw,$cursor,$match['offset']-$cursor),ENT_QUOTES,'UTF-8');
                $label = $match['declined'] ? $match['raw'] : '@'.$match['name'];
                $out .= '<span class="md-mention" data-mention-user-id="'.(int)$match['user']['id'].'">'.htmlspecialchars($label,ENT_QUOTES,'UTF-8').'</span>';
                $cursor = $match['offset']+strlen($match['raw']);
            }
            $part = $out.htmlspecialchars(substr($raw,$cursor),ENT_QUOTES,'UTF-8');
        }
        unset($part);
        return implode('',$parts);
    }
}
