<?php
require_once __DIR__ . '/integration_helpers.php';

foreach (['2026-12-30 20:59:59'=>false, '2026-12-30 21:00:00'=>true,
          '2027-01-14 20:59:59'=>true, '2027-01-14 21:00:00'=>false] as $utc=>$winter) {
    $now = new DateTimeImmutable($utc, new DateTimeZone('UTC'));
    check(Domain\Snowball::available(false, $now) === $winter, "viewer access at $utc UTC");
    check(Domain\Snowball::available(true, $now), "administrator access at $utc UTC");
}
it_done();
