<?php
namespace Domain;

final class Snowball {
    public static function available(bool $isAdmin, ?\DateTimeImmutable $now = null): bool {
        return $isAdmin || SiteAppearance::isWinter($now ?? new \DateTimeImmutable());
    }
}
