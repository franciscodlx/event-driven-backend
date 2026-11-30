<?php

declare(strict_types=1);

namespace Messaging\Infrastructure\Database;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;

/**
 * Single place that decides how timestamps are written to and read from the database
 * (UTC, microsecond precision, lexicographically sortable for engines without native types).
 */
final class DbTime
{
    public static function format(DateTimeInterface $time): string
    {
        return DateTimeImmutable::createFromInterface($time)
            ->setTimezone(new DateTimeZone('UTC'))
            ->format('Y-m-d H:i:s.u');
    }

    public static function parse(string $value): DateTimeImmutable
    {
        return (new DateTimeImmutable($value, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('UTC'));
    }

    public static function parseNullable(?string $value): ?DateTimeImmutable
    {
        return $value === null ? null : self::parse($value);
    }
}
