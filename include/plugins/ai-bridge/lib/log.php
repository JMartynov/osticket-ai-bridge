<?php
// SPDX-License-Identifier: GPL-2.0-only
// osticket-ai-bridge: one line per call in PHP's error log. Never texts, names, addresses or keys.

namespace AiBridge;

final class Log
{
    /** @var string[] */
    private static array $remarks = array();

    public static function add(string $remark): void
    {
        self::$remarks[] = $remark;
    }

    /** Class and place only: a message can contain values, such as a part of an SQL statement. */
    public static function failure(\Throwable $e): void
    {
        self::add(sprintf('%s in %s:%d', get_class($e), basename($e->getFile()), $e->getLine()));
    }

    public static function write(string $requestId, string $endpoint, int $status, float $startedAt): void
    {
        error_log(sprintf('ai-bridge %s %s %d %dms%s', $requestId, $endpoint, $status,
            (microtime(true) - $startedAt) * 1000, self::$remarks ? ' ' . implode('; ', self::$remarks) : ''));
    }
}
