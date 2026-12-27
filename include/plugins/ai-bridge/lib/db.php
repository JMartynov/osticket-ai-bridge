<?php
// SPDX-License-Identifier: GPL-2.0-only
// osticket-ai-bridge: the only place that talks to the database directly. It can read and take a
// named lock, nothing else; all changes go through osTicket's own classes.

namespace AiBridge;

final class Db
{
    private const LOCK_WAIT_S = 5;
    /** Error numbers for a query that was too much: time limit of MariaDB and MySQL, limit of the text index. */
    private const STOPPED = array(1969, 3024, 188);

    /**
     * Runs a SELECT. Each "?" is replaced by a value: numbers as numbers, text quoted, a list as
     * (1, 2, 3). An empty list becomes (NULL) and matches nothing.
     *
     * @return array<int, array<string, ?string>>
     */
    public static function rows(string $select, array $values = array()): array
    {
        return self::fetch(self::filled($select, $values));
    }

    /** Like rows(), but the database stops the query after some seconds: SEARCH_TIMEOUT. */
    public static function limited(int $seconds, string $select, array $values): array
    {
        $sql = self::filled($select, $values);
        $isMaria = str_contains((string) self::row('SELECT VERSION() AS version')['version'], 'MariaDB');
        // Older versions of MySQL than 5.7 read the hint as a comment and have no limit.
        $sql = $isMaria ? "SET STATEMENT max_statement_time=$seconds FOR $sql"
            : preg_replace('/^SELECT/', 'SELECT /*+ MAX_EXECUTION_TIME(' . 1000 * $seconds . ') */', $sql);
        try {
            return self::fetch($sql);
        } catch (\RuntimeException $e) {
            throw in_array($e->getCode(), self::STOPPED, true) ? new ApiError('SEARCH_TIMEOUT') : $e;
        }
    }

    private static function filled(string $select, array $values): string
    {
        $parts = explode('?', $select);
        if (!preg_match('/^\s*SELECT\s/', $select) || count($parts) !== count($values) + 1) {
            throw new \LogicException('only SELECT with one value for each question mark');
        }
        $sql = array_shift($parts);
        foreach ($parts as $i => $part) {
            $sql .= self::literal($values[$i]) . $part;
        }
        return $sql;
    }

    private static function fetch(string $sql): array
    {
        // No error logging by osTicket: it would store the statement and mail it to the administrator.
        $result = db_query($sql, false);
        if (!$result) {
            throw new \RuntimeException('database error ' . (int) db_errno(), (int) db_errno());
        }
        $rows = array();
        while ($row = db_fetch_array($result)) {
            $rows[] = $row;
        }
        return $rows;
    }

    public static function row(string $select, array $values = array()): ?array
    {
        return self::rows($select, $values)[0] ?? null;
    }

    public static function number(string $select, array $values = array()): int
    {
        $row = self::row($select, $values);
        return $row ? (int) reset($row) : 0;
    }

    /** @return int[] the first column */
    public static function ids(string $select, array $values = array()): array
    {
        return array_map(static fn ($row) => (int) reset($row), self::rows($select, $values));
    }

    /** One bridge call at a time per ticket. The database frees the lock when PHP dies (E-06). */
    public static function withTicketLock(int $ticketId, callable $work): mixed
    {
        return self::withLock(self::lock((string) $ticketId, self::LOCK_WAIT_S) ?? throw new ApiError('BUSY'), $work);
    }

    /** At most so many searches at a time, for the whole helpdesk. Without a free place: BUSY, no waiting. */
    public static function withSearchPlace(int $places, callable $work): mixed
    {
        $lock = null;
        for ($place = 1; $lock === null && $place <= $places; $place++) {
            $lock = self::lock("search-$place", 0);
        }
        return self::withLock($lock
            ?? throw new ApiError('BUSY', array(), 'Too many searches at the same time. Try again in a few seconds.'), $work);
    }

    /** @return string|null the lock's name if this connection has it now */
    private static function lock(string $what, int $wait): ?string
    {
        // Lock names are shared by all databases of a server.
        $name = 'aib-' . substr(hash('sha256', DBNAME . '|' . TABLE_PREFIX), 0, 12) . "-$what";
        return self::number('SELECT GET_LOCK(?, ?)', array($name, $wait)) === 1 ? $name : null;
    }

    private static function withLock(string $name, callable $work): mixed
    {
        try {
            return $work();
        } finally {
            self::release($name);
        }
    }

    /** A failure here must not hide what the work has done; the database frees the lock with the connection. */
    private static function release(string $name): void
    {
        try {
            self::rows('SELECT RELEASE_LOCK(?) AS released', array($name));
        } catch (\Throwable $e) {
            Log::failure($e);
        }
    }

    private static function literal(mixed $value): string
    {
        if (is_array($value)) {
            return '(' . ($value ? implode(', ', array_map(array(self::class, 'literal'), $value)) : 'NULL') . ')';
        }
        return is_int($value) ? (string) $value : db_real_escape((string) $value, true);
    }
}
