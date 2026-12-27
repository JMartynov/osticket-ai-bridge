<?php
// SPDX-License-Identifier: GPL-2.0-only
// osticket-ai-bridge: position in the sweeps of /changes. Holds only numbers.

namespace AiBridge;

final class Cursor
{
    /**
     * @param int[] $from newest entry id, newest event id, time: what this sweep starts after
     * @param int[] $next the same for the sweep after this one, fixed when this one began
     */
    public function __construct(
        public readonly array $from,
        public readonly array $next,
        public readonly int $afterTicket
    ) {
    }

    public function encode(): string
    {
        return self::pack(array('v' => 1, 'f' => $this->from, 'n' => $this->next, 'a' => $this->afterTicket));
    }

    public static function decode(string $text): self
    {
        $data = self::unpack($text);
        $ok = ($data['v'] ?? null) === 1 && self::numbers($data['f'] ?? null, 3)
            && self::numbers($data['n'] ?? null, 3) && self::numbers(array($data['a'] ?? null), 1);
        if (!$ok) {
            throw ApiError::invalid('cursor', 'is not one of this bridge');
        }
        return new self($data['f'], $data['n'], $data['a']);
    }

    public static function pack(array $data): string
    {
        return rtrim(strtr(base64_encode(json_encode($data)), '+/', '-_'), '=');
    }

    /** @return array empty when the text is something else */
    public static function unpack(string $text): array
    {
        $json = strlen($text) <= 300 ? base64_decode(strtr($text, '-_', '+/'), true) : false;
        $data = $json === false ? null : json_decode($json, true);
        return is_array($data) ? $data : array();
    }

    public static function numbers(mixed $list, int $count): bool
    {
        return is_array($list) && array_is_list($list) && count($list) === $count
            && count(array_filter($list, static fn ($n) => is_int($n) && $n >= 0)) === $count;
    }
}
