<?php
// SPDX-License-Identifier: GPL-2.0-only
// osticket-ai-bridge: reads the values of a request. Unknown names are refused.

namespace AiBridge;

final class Input
{
    private const MAX_ID = 4294967295;
    private array $asked = array();

    public function __construct(private readonly array $data)
    {
    }

    public function has(string $name): bool
    {
        $this->asked[$name] = true;
        return array_key_exists($name, $this->data);
    }

    public function raw(string $name, bool $required = true): mixed
    {
        $isGiven = $this->has($name);
        self::check($isGiven || !$required, $name, 'is missing');
        return $isGiven ? $this->data[$name] : null;
    }

    /** Call it after all names were asked for and before anything is done. */
    public function finish(): void
    {
        if (array_diff_key($this->data, $this->asked)) {
            throw new ApiError('VALIDATION_ERROR', array(), 'The request contains an unknown field.');
        }
    }

    public function id(string $name): int
    {
        return self::checkId($name, $this->raw($name));
    }

    /** An id or another number in the address, where everything is text. */
    public function queryNumber(string $name, int $default, int $min = 1, int $max = self::MAX_ID): int
    {
        $value = $this->raw($name, false);
        if ($value === null) {
            return $default;
        }
        $isNumber = is_string($value) && preg_match('/^\d{1,10}\z/', $value);
        self::check($isNumber && self::isBetween((int) $value, $min, $max), $name, "must be a number from $min to $max");
        return (int) $value;
    }

    /** A number in a JSON body. */
    public function number(string $name, int $default, int $min, int $max): int
    {
        if ($this->isLeftOut($name, false)) {
            return $default;
        }
        $value = $this->raw($name);
        self::check(is_int($value) && self::isBetween($value, $min, $max), $name, "must be a number from $min to $max");
        return $value;
    }

    public function limit(): int
    {
        return $this->queryNumber('limit', 50, 1, 100);
    }

    /** Seconds since 1970, or null when it is not given. */
    public function time(string $name, bool $required = true): ?int
    {
        if ($this->isLeftOut($name, $required)) {
            return null;
        }
        $time = self::parsedTime($this->raw($name));
        self::check($time !== null, $name, 'must be a time such as 2026-12-23T09:15:02Z');
        return $time;
    }

    public function match(string $name, string $pattern, bool $required = true): ?string
    {
        if ($this->isLeftOut($name, $required)) {
            return null;
        }
        $value = $this->raw($name);
        self::check(is_string($value) && preg_match("/^(?:$pattern)\\z/", $value), $name, 'has a wrong form');
        return $value;
    }

    public function flag(string $name): bool
    {
        $value = $this->raw($name);
        self::check(is_bool($value), $name, 'must be true or false');
        return $value;
    }

    /** @return int[] */
    public function ids(string $name, int $max): array
    {
        $value = $this->raw($name);
        $isList = is_array($value) && array_is_list($value);
        self::check($isList && count($value) <= $max, $name, "must be a list of at most $max ids");
        return array_map(static fn ($id) => self::checkId($name, $id), $value);
    }

    /** @return array<string, ?int> an object with some of the allowed names */
    public function idMap(string $name, array $allowed, bool $nullable): array
    {
        $value = $this->raw($name);
        $isFilled = is_array($value) && $value;
        self::check($isFilled && !array_diff_key($value, array_flip($allowed)), $name,
            'must contain at least one known field and no other');
        $given = $nullable ? array_filter($value, static fn ($id) => $id !== null) : $value;
        foreach ($given as $field => $id) {
            self::checkId("$name.$field", $id);
        }
        return $value;
    }

    private function isLeftOut(string $name, bool $required): bool
    {
        return !$required && !$this->has($name);
    }

    private static function parsedTime(mixed $value): ?int
    {
        if (!is_string($value) || !preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ\z/', $value)) {
            return null;
        }
        $time = \DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s\Z', $value, new \DateTimeZone('UTC'));
        return $time && $time->format('Y-m-d\TH:i:s\Z') === $value ? $time->getTimestamp() : null;
    }

    private static function checkId(string $name, mixed $value): int
    {
        self::check(is_int($value) && self::isBetween($value, 1, self::MAX_ID), $name, 'must be a positive whole number');
        return $value;
    }

    private static function isBetween(int $value, int $min, int $max): bool
    {
        return $value >= $min && $value <= $max;
    }

    private static function check(mixed $isValid, string $name, string $problem): void
    {
        if (!$isValid) {
            throw ApiError::invalid($name, $problem);
        }
    }
}
