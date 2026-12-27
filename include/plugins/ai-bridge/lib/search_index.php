<?php
// SPDX-License-Identifier: GPL-2.0-only
// osticket-ai-bridge: osTicket's own search index, for reading only. It also holds internal notes and
// form fields (E-22, E-28); the condition here never lets them decide.

namespace AiBridge;

final class SearchIndex
{
    private const FIELDS = array('number', 'subject', 'messages', 'replies');

    public static function read(string $text): SearchText
    {
        $limits = Db::row('SELECT @@innodb_ft_min_token_size AS shortest, @@innodb_ft_enable_stopword AS has_common');
        $common = $limits['has_common'] ? array_column(
            Db::rows('SELECT value FROM information_schema.INNODB_FT_DEFAULT_STOPWORD'), 'value') : array();
        $search = SearchText::of($text, (int) $limits['shortest'], $common);
        if (!$search->words) {
            throw ApiError::invalid('text', 'has no word that can be searched for');
        }
        if (count($search->words) > SearchText::MAX_WORDS) {
            throw ApiError::invalid('text', 'has more than ' . SearchText::MAX_WORDS . ' words to search for; use fewer words');
        }
        return $search;
    }

    /**
     * Tickets with all words in one message or reply, or all in number and subject, as a table to join.
     * In a condition with IN the database would run the search again for every ticket.
     *
     * @return array{0: string, 1: array}
     */
    public static function hits(SearchText $search): array
    {
        $index = TABLE_PREFIX . '_search';
        $patterns = $search->patterns();
        // The title of a ticket is its number and subject; its content is form fields and is not read.
        $inTitle = implode(' AND ', array_fill(0, count($patterns), 'x.title LIKE ?'));
        return array("(SELECT th.object_id AS ticket_id FROM $index x JOIN " . THREAD_ENTRY_TABLE
            . ' e ON e.id = x.object_id JOIN ' . THREAD_TABLE . " th ON th.id = e.thread_id WHERE x.object_type = 'H'"
            . " AND e.type IN ('M', 'R') AND (e.flags & ?) = 0 AND th.object_type = 'T'"
            . ' AND MATCH (x.title, x.content) AGAINST (? IN BOOLEAN MODE)'
            . " UNION SELECT x.object_id FROM $index x WHERE x.object_type = 'T' AND $inTitle)",
            array(\ThreadEntry::FLAG_HIDDEN, $search->expression(), ...$patterns));
    }

    public static function describe(SearchText $search): array
    {
        return array('fields' => self::FIELDS, 'ignored_words' => $search->ignored, 'is_index_complete' => self::isComplete());
    }

    /** osTicket's scheduled task sets "reindex" to 0 when every old entry is in the index. */
    private static function isComplete(): bool
    {
        $row = Db::row('SELECT value FROM ' . CONFIG_TABLE . " WHERE namespace = 'mysqlsearch' AND `key` = 'reindex'");
        return $row !== null && $row['value'] === '0';
    }
}
