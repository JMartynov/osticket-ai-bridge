<?php
// SPDX-License-Identifier: GPL-2.0-only
// osticket-ai-bridge: the correlation id, a visible last line "[ref:<id>]" of a note. Hidden places
// do not survive in every osTicket version (docs/correlation-id-note.md).

namespace AiBridge;

final class Correlation
{
    public const PATTERN = '[A-Za-z0-9._:-]{8,128}';

    public static function mark(string $text, string $id): string
    {
        return rtrim($text) . "\n\n[ref:$id]";
    }

    /** @return array{0: string, 1: ?string} the text without the mark, and the id */
    public static function split(string $text): array
    {
        // Only the last line is the bridge's own place. A mark quoted in the text stays text.
        if (preg_match('/(?:^|\n)\[ref:(' . self::PATTERN . ')\]\s*\z/', $text, $found, PREG_OFFSET_CAPTURE)) {
            return array(rtrim(substr($text, 0, $found[0][1])), $found[1][0]);
        }
        return array($text, null);
    }
}
