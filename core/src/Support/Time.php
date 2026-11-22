<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Support;

/** Database time values: always UTC `Y-m-d H:i:s`. */
final class Time
{
    private function __construct()
    {
    }

    public static function utc(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    public static function fromUtc(string $value): \DateTimeImmutable
    {
        $time = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new \DateTimeZone('UTC'));

        return $time !== false ? $time : new \DateTimeImmutable('@0');
    }

    /** Unix milliseconds of a time (the SDK cookies carry milliseconds). */
    public static function milliseconds(\DateTimeImmutable $time): int
    {
        return (int) floor((float) $time->format('U.u') * 1000);
    }
}
