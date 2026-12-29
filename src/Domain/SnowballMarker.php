<?php
namespace Domain;

use Infra\ConfigManager;

/** Only guarded delivery appends a trusted suffix, after cleaning the generated reply. */
final class SnowballMarker {
    // Appended after HTML escaping. A participant typing this delimiter stores &amp;#10;.
    private const PREFIX = '&#10;[[snowball:';

    public static function isBot(int $userId): bool {
        return $userId > 0 && $userId === (int)ConfigManager::getInstance()->getOption('ai_bot_user_id', 0);
    }

    public static function strip(string $text): string {
        // Replace with a space so two fragments cannot join into a new marker.
        return trim(preg_replace('/\[\[\s*snowball\s*:[^\]\r\n]*\]\]/i', ' ', $text));
    }

    public static function marker(int $target): string {
        if ($target < 1) throw new \InvalidArgumentException('Invalid snowball target');
        return self::PREFIX.$target.']]';
    }

    public static function extract(array &$row, bool $effect): void {
        if (!str_contains($row['message'], self::PREFIX)) return;
        if (!preg_match('/&#10;\[\[snowball:([1-9][0-9]{0,9})\]\]\z/', $row['message'], $match)) return;
        $row['message'] = substr($row['message'], 0, -strlen($match[0]));
        if (!$effect || !self::isBot((int)$row['user_id'])) return;
        $target = (int)$match[1];
        // The same cached, consent-filtered directory is used to render mentions.
        foreach (UserMention::directory() as $user) {
            if ((int)$user['id'] === $target) {
                $row['snowball'] = ['target'=>$target];
                break;
            }
        }
    }

    /** Strip before LIKE, LIMIT, excerpt truncation and memory signatures on direct SQL reads. */
    public static function visibleSql(bool $joined = false): string {
        $prefix = $joined ? 'cm.' : '';
        $delimiter = self::PREFIX;
        return "SUBSTRING_INDEX({$prefix}message,'$delimiter',1)";
    }
}
