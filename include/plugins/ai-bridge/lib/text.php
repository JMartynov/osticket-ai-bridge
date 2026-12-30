<?php
// SPDX-License-Identifier: GPL-2.0-only
// osticket-ai-bridge: plain text in and out (docs/api-contract.md, section 4 "Text").

namespace AiBridge;

final class Text
{
    /** Bytes after escaping. Above 65,535 osTicket moves the text to a file (E-04). */
    public const MAX_BYTES = 60000;
    public const MAX_OUT = 100000;
    /**
     * osTicket keeps articles, canned responses and form answers in columns of the type TEXT, and switches off the
     * database's strict mode. A longer text loses its end there without an error.
     */
    private const COLUMN_BYTES = 65535;
    private const LONGEST_CHARACTER = 4;

    /** What osTicket 1.16.6 to 1.18.5 removes (E-03), and everything its 3-byte tables cannot hold. */
    private const LOST = array(
        array(0x00A9, 0x00AE), array(0x2310, 0x231F), array(0x2322, 0x232F),
        array(0x23E0, 0x23FF), array(0x2702, 0x27B0), array(0x10000, 0x10FFFF),
    );
    /** Removed only by newer versions; asked from osTicket itself. */
    private const MAYBE_LOST = array(0x00B0, 0x00BA);

    /**
     * Every character that Unicode form NFC can replace, join or reorder; some more are in the ranges.
     * A text without them is in this form already.
     */
    private const NOT_SURELY_NFC = '/[\p{M}\x{374}\x{37E}\x{387}\x{958}-\x{95F}\x{9DC}-\x{9DF}\x{A33}-\x{A5E}\x{B5C}\x{B5D}'
        . '\x{F43}-\x{F69}\x{1160}-\x{11FF}\x{1F71}-\x{1FFD}\x{2126}\x{212A}\x{212B}\x{2329}\x{232A}\x{2ADC}'
        . '\x{F900}-\x{FAFF}\x{FB1D}-\x{FB4E}\x{10000}-\x{10FFFF}]/u';
    /** What the client's hash counts as white space; "\s" would also match U+180E. */
    private const SPACES = '/[\t\n\r \x{85}\x{A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}]+/u';

    private const READABLE = array(
        "\u{00A9}" => '(c)', "\u{00AE}" => '(R)', "\u{00AA}" => 'a', "\u{00AB}" => '"', "\u{00AC}" => 'not ',
        "\u{00BA}" => 'o', "\u{2705}" => '(ok)', "\u{2714}" => '(ok)', "\u{2713}" => '(ok)',
        "\u{274C}" => '(no)', "\u{2716}" => '(no)', "\u{2717}" => '(no)', "\u{2757}" => '!', "\u{2753}" => '?',
        "\u{27A1}" => '->', "\u{2764}" => '(heart)', "\u{23F3}" => '(waiting)', "\u{231B}" => '(waiting)',
        "\u{1F6A8}" => '(warning)', "\u{1F6D1}" => '(stop)', "\u{1F534}" => '(red)', "\u{1F7E1}" => '(yellow)',
        "\u{1F7E2}" => '(green)', "\u{1F44D}" => '(thumbs up)', "\u{1F44E}" => '(thumbs down)',
        "\u{1F64F}" => '(thanks)', "\u{1F600}" => '(smile)', "\u{1F603}" => '(smile)', "\u{1F604}" => '(smile)',
        "\u{1F60A}" => '(smile)', "\u{1F642}" => '(smile)', "\u{1F609}" => '(wink)', "\u{1F622}" => '(sad)',
        "\u{1F641}" => '(sad)', "\u{1F4A1}" => '(idea)', "\u{1F41B}" => '(bug)', "\u{1F4CE}" => '(attachment)',
    );

    /** @return array<array{0: int, 1: int}> first and last character of each range */
    public static function lostRanges(): array
    {
        $ranges = self::LOST;
        foreach (self::MAYBE_LOST as $code) {
            if (\Format::strip_emoticons(mb_chr($code, 'UTF-8')) === '') {
                $ranges[] = array($code, $code);
            }
        }
        sort($ranges);
        return $ranges;
    }

    /** @return string[] "U+1F600" for each character of the text that osTicket would lose */
    public static function lostCharacters(string $text): array
    {
        return self::characters(self::lostPattern(), $text);
    }

    /** From PHP's module "intl" or, since 1.17, from osTicket. The hash of a reply needs it for some characters. */
    public static function canNormalize(): bool
    {
        return class_exists('Normalizer');
    }

    /**
     * Without "intl" a reply with these characters could not be found again by the client's hash.
     *
     * @return string[]
     */
    public static function unsureCharacters(string $text): array
    {
        return self::canNormalize() ? array() : self::characters(self::NOT_SURELY_NFC, $text);
    }

    /**
     * osTicket fills the mail template after it has put the text in, so "%{signature}" in a text
     * would become the signature. Nobody approved that.
     *
     * @return string[]
     */
    public static function variables(string $text): array
    {
        return preg_match('/%(\{|%7B)/', $text) ? array('%{') : array();
    }

    /** @return string[] */
    private static function characters(string $pattern, string $text): array
    {
        preg_match_all($pattern, $text, $found);
        $codes = array_map(static fn ($c) => sprintf('U+%04X', mb_ord($c, 'UTF-8')), $found[0]);
        return array_values(array_unique($codes));
    }

    /** The text with a readable form for everything osTicket would remove. For notes only. */
    public static function readable(string $text): string
    {
        if (!self::lostCharacters($text)) {
            return $text;
        }
        if (str_contains($text, "\u{00AB}")) {
            $text = str_replace("\u{00BB}", '"', $text);
        }
        if (in_array(array(0x00B0, 0x00B0), self::lostRanges(), true)) {
            $text = preg_replace(array('/ ?\x{00B0} ?(?=[CFK]\b)/u', '/ ?\x{00B0}/u'), array(' degrees ', ' degrees'), $text);
        }
        // An emoji can carry a variation sign, a joiner or a skin colour; they belong to it.
        return preg_replace_callback(
            '/' . trim(self::lostPattern(), '/u') . '[\x{FE0E}\x{FE0F}\x{200D}\x{1F3FB}-\x{1F3FF}]*/u',
            static fn ($m) => self::READABLE[mb_substr($m[0], 0, 1, 'UTF-8')] ?? '',
            $text
        );
    }

    /** Plain text as osTicket's text format wants it; exact in all four versions (E-02). */
    public static function escaped(string $text): string
    {
        return htmlspecialchars($text, ENT_NOQUOTES, 'UTF-8');
    }

    /** Checks a text of a request; line breaks become \n. */
    public static function accept(string $field, mixed $value, int $maxBytes = self::MAX_BYTES): string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
            throw ApiError::invalid($field, 'must be a text in UTF-8');
        }
        $value = str_replace(array("\r\n", "\r"), "\n", $value);
        if (preg_match('/[\x{00}-\x{08}\x{0B}-\x{1F}\x{7F}-\x{9F}]/u', $value)) {
            throw ApiError::invalid($field, 'contains control characters');
        }
        if (trim($value) === '') {
            throw ApiError::invalid($field, 'must not be empty');
        }
        self::checkSize($field, $value, $maxBytes);
        return $value;
    }

    public static function checkSize(string $field, string $value, int $maxBytes = self::MAX_BYTES): void
    {
        if (strlen(self::escaped($value)) > $maxBytes) {
            throw ApiError::invalid($field, "is longer than $maxBytes bytes");
        }
    }

    /** A stored body as plain text. "-" is osTicket's sign for an empty message. */
    public static function fromStored(string $body, string $format): string
    {
        if (trim($body) === '-') {
            return '';
        }
        return $format === 'html' ? self::fromHtml($body) : self::decode($body);
    }

    /** Decodes once, so a text such as "&lt;b&gt;" that a person typed stays as typed. */
    public static function decode(string $stored): string
    {
        return html_entity_decode($stored, ENT_QUOTES, 'UTF-8');
    }

    public static function fromHtml(string $html): string
    {
        $html = str_replace(array("\r\n", "\r"), "\n", $html);
        $text = preg_replace('~<(script|style|head|title)\b.*?</\1\s*>|<!--.*?-->~is', '', $html) ?? $html;
        if (preg_match('~<[a-z!/]~i', $text)) {
            $parts = preg_split('~(<pre\b.*?</pre\s*>)~is', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: array($text);
            foreach ($parts as $i => $part) {
                // Outside <pre>, a line break in the source is only a space.
                $parts[$i] = $i % 2 ? "\n$part\n" : self::lines(preg_replace('/[ \t\n]+/', ' ', $part));
            }
            $text = implode('', $parts);
            $text = self::decode(strip_tags($text));
            $text = preg_replace(array('/[ \t]+\n/', '/\n{3,}/'), array("\n", "\n\n"), $text);
        } else {
            $text = self::decode($text);
        }
        return trim(str_replace("\u{00A0}", ' ', $text));
    }

    /** @return array{0: string, 1: bool} the text for an answer and whether it was cut */
    public static function cut(string $text): array
    {
        $text = mb_scrub($text, 'UTF-8');
        return mb_strlen($text, 'UTF-8') > self::MAX_OUT
            ? array(mb_substr($text, 0, self::MAX_OUT, 'UTF-8'), true)
            : array($text, false);
    }

    /**
     * A full column has most likely lost the end of its text. A text that just fits is marked, too: nobody can tell them apart.
     *
     * @param string $stored the value of the column, $text what the answer makes of it
     * @return array{0: string, 1: bool} the text for an answer and whether its end is missing
     */
    public static function fromColumn(string $stored, string $text): array
    {
        list($text, $isCut) = self::cut($text);
        $free = self::COLUMN_BYTES - strlen($stored);
        return array($text, $isCut || ($free >= 0 && $free < self::LONGEST_CHARACTER));
    }

    /** For comparing texts: osTicket changes white space on its own (E-02). */
    public static function normalized(string $text): string
    {
        if (self::canNormalize()) {
            $text = \Normalizer::normalize($text, \Normalizer::FORM_C) ?: $text;
        }
        return trim(preg_replace(self::SPACES, ' ', $text) ?? $text);
    }

    public static function matchHash(string $text): string
    {
        return hash('sha256', self::normalized($text));
    }

    /** Tags that end a line, with the spaces around them, become line breaks. */
    private static function lines(string $html): string
    {
        // Lines, unlike paragraphs, have no empty line between them.
        $html = preg_replace('~</(div|tr|li)\s*>\s*(?=<\1\b)~i', '', $html);
        return preg_replace(
            array('~\s*<br\b[^>]*>\s*~i', '~\s*<li\b[^>]*>\s*~i', '~\s*</(td|th)\s*>\s*~i',
                '~\s*</?(p|div|h[1-6]|ul|ol|table|tr|blockquote|hr|section|article)\b[^>]*>\s*~i'),
            array("\n", "\n- ", "\t", "\n"),
            $html
        );
    }

    private static function lostPattern(): string
    {
        $class = '';
        foreach (self::lostRanges() as list($first, $last)) {
            $class .= sprintf('\x{%X}-\x{%X}', $first, $last);
        }
        return "/[$class]/u";
    }
}
