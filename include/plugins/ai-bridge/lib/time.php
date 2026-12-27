<?php
// SPDX-License-Identifier: GPL-2.0-only
// osticket-ai-bridge: times as text. The database converts them (UNIX_TIMESTAMP), because osTicket's
// own conversion can be one hour wrong (E-14).

namespace AiBridge;

final class Time
{
    public static function text(int $time): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $time);
    }

    /** From UNIX_TIMESTAMP(); older versions store 0000-00-00 for "none", which becomes 0. */
    public static function orNull(?string $time): ?string
    {
        return (int) $time > 0 ? self::text((int) $time) : null;
    }

    public static function now(): int
    {
        return Db::number('SELECT UNIX_TIMESTAMP()');
    }
}
