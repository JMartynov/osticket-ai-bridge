<?php
// SPDX-License-Identifier: GPL-2.0-only
// osticket-ai-bridge: access keys. Only hashes are stored; a plain SHA-256 is enough because a key
// is long and random, unlike a password.

namespace AiBridge;

final class Keys
{
    public const READING = 'reading';
    public const ACTION = 'action';

    public static function hash(string $key): string
    {
        return 'sha256:' . hash('sha256', $key);
    }

    /** Long enough and not something like "aaaa…". Real randomness cannot be proven here. */
    public static function isStrong(string $key): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{43,128}\z/', $key) === 1
            && count(array_unique(str_split($key))) >= 10;
    }

    /**
     * Which key the caller has, or null. $stored maps "reading"/"action" to lists of hashes.
     * Empty values never match, and if two stored keys are equal, none is accepted.
     */
    public static function match(string $presented, array $stored): ?string
    {
        $known = array_merge(...array_values($stored));
        $known = array_filter($known, static fn ($hash) => preg_match('/^sha256:[0-9a-f]{64}\z/', (string) $hash));
        if (!self::isStrong($presented) || count(array_unique($known)) !== count($known)) {
            return null;
        }
        $found = null;
        foreach ($stored as $kind => $hashes) {
            foreach ($hashes as $hash) {
                if (in_array($hash, $known, true) && hash_equals($hash, self::hash($presented))) {
                    $found = $kind;
                }
            }
        }
        return $found;
    }
}
