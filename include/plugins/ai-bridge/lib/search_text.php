<?php
// SPDX-License-Identifier: GPL-2.0-only
// osticket-ai-bridge: a search text as the words that osTicket's index can answer (E-23).

namespace AiBridge;

final class SearchText
{
    /** Many frequent words delay the database's time limit by seconds; 10 do not. */
    public const MAX_WORDS = 10;
    /** InnoDB's own limit for one word (innodb_ft_max_token_size, default). */
    private const LONGEST_WORD = 84;

    /**
     * @param string[] $words what is searched for
     * @param string[] $ignored words the index does not have
     */
    private function __construct(public readonly array $words, public readonly array $ignored)
    {
    }

    /** @param string[] $common words the database leaves out of its index */
    public static function of(string $text, int $shortest, array $common): self
    {
        $words = array();
        $ignored = array();
        // Signs separate words, as in the index: "read-only" is "read" and "only". Phrases would be more exact,
        // but the database does not stop them at the time limit.
        $all = preg_split('/[^\p{L}\p{N}\p{M}_]+/u', Text::normalized($text), -1, PREG_SPLIT_NO_EMPTY);
        foreach (array_unique($all) as $word) {
            if (self::isIndexed($word, $shortest, $common)) {
                $words[] = $word;
            } else {
                $ignored[] = $word;
            }
        }
        return new self($words, $ignored);
    }

    /** For MATCH … AGAINST (… IN BOOLEAN MODE): every word is required, as the beginning of a word. */
    public function expression(): string
    {
        return '+' . implode('* +', $this->words) . '*';
    }

    /** @return string[] for LIKE: the same words anywhere in a text */
    public function patterns(): array
    {
        return array_map(static fn ($word) => '%' . addcslashes($word, '\\%_') . '%', $this->words);
    }

    private static function isIndexed(string $word, int $shortest, array $common): bool
    {
        $length = mb_strlen($word, 'UTF-8');
        // osTicket's connection to the database cannot carry characters of four bytes; it would cut the word.
        return $length >= $shortest && $length <= self::LONGEST_WORD && !preg_match('/[\x{10000}-\x{10FFFF}]/u', $word)
            && !in_array(mb_strtolower($word, 'UTF-8'), $common, true);
    }
}
