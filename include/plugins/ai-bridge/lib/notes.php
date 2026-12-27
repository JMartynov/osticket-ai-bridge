<?php
// SPDX-License-Identifier: GPL-2.0-only
// osticket-ai-bridge: writes one internal note, at most once per correlation id.

namespace AiBridge;

final class Notes
{
    private const TITLE = 'AI agent';

    public function __construct(private readonly Tickets $tickets, private readonly Bot $bot)
    {
    }

    /** @return array{0: int, 1: array} HTTP status and answer */
    public function add(int $ticketId, Input $input): array
    {
        $given = Text::accept('body', $input->raw('body'));
        $correlation = $input->match('correlation_id', Correlation::PATTERN);
        $expected = $input->raw('expected_version') === null ? null : $input->match('expected_version', 'v1-[0-9a-f]{16,64}');
        $title = self::title($input);
        $input->finish();
        $text = Text::readable($given);
        if (trim($text) === '') {
            throw ApiError::invalid('body', 'contains only characters that osTicket cannot keep');
        }
        Text::checkSize('body', $text);
        $this->bot->requireVisible($ticketId);

        return Db::withTicketLock($ticketId, function () use ($ticketId, $text, $given, $correlation, $expected, $title) {
            $row = $this->tickets->one($ticketId);
            // Before the version check: a repeat must find its first result, which changed the version.
            $earlier = $this->find($row, $correlation);
            if ($earlier) {
                return array(200, $this->result($ticketId, $earlier, true, false));
            }
            if ($expected === null) {
                Log::add('without version check');
            } elseif ($expected !== $row['version']) {
                throw new ApiError('STALE_CONTEXT');
            }
            self::requireWritable($row);
            $ticket = $this->bot->ticket($ticketId);
            $note = Write::once(fn () => $this->bot->act(function () use ($ticket, $title, $text, $correlation) {
                $errors = array();
                $body = new \TextThreadEntryBody(Text::escaped(Correlation::mark($text, $correlation)));
                return $ticket->postNote(array('title' => $title, 'note' => $body), $errors, $this->bot->staff, false);
            }));
            $stored = Write::check(fn () => $this->readBack((int) $note->getId(), $correlation));
            $isChanged = $text !== $given || Text::normalized($stored['text']) !== Text::normalized($text);
            return array(201, Write::check(fn () => $this->result($ticketId, $stored['mark'], false, $isChanged)));
        });
    }

    private function find(array $row, string $correlation): ?array
    {
        return (new Thread($this->bot))->noteMarks((int) $row['thread_id'], $correlation)[0] ?? null;
    }

    private static function requireWritable(array $row): void
    {
        if ($row['state'] === 'archived') {
            throw new ApiError('ACTION_NOT_POSSIBLE', array('ticket_archived'));
        }
        // osTicket puts such a note where nobody sees it in the parent (E-18).
        if (Tickets::isMergedChild($row)) {
            throw new ApiError('ACTION_NOT_POSSIBLE', array('ticket_merged'));
        }
    }

    private static function title(Input $input): string
    {
        if (!$input->has('title')) {
            return self::TITLE;
        }
        $title = Text::accept('title', $input->raw('title'));
        if (mb_strlen($title, 'UTF-8') > 100 || preg_match('/[<>&\n\t]/', $title)) {
            throw ApiError::invalid('title', 'must be one line of at most 100 characters without < > &');
        }
        return trim(Text::readable($title)) ?: self::TITLE;
    }

    private function readBack(int $noteId, string $correlation): array
    {
        $row = Db::row('SELECT id, body, format, UNIX_TIMESTAMP(created) AS created FROM ' . THREAD_ENTRY_TABLE
            . ' WHERE id = ?', array($noteId));
        list($text, $found) = Correlation::split(Thread::body($row ?? array('id' => 0, 'body' => '-', 'format' => 'text')));
        if ($found !== $correlation) {
            throw new \RuntimeException('the stored note has no correlation id');
        }
        return array('text' => $text, 'mark' => array('note_id' => $noteId, 'correlation_id' => $correlation,
            'created_at' => Time::text((int) $row['created'])));
    }

    private function result(int $ticketId, array $mark, bool $existed, bool $isChanged): array
    {
        return array(
            'note_id' => $mark['note_id'],
            'ticket_id' => $ticketId,
            'correlation_id' => $mark['correlation_id'],
            'already_existed' => $existed,
            'text_changed' => $isChanged,
            'new_version' => $this->tickets->load(array($ticketId))[$ticketId]['version'],
            'created_at' => $mark['created_at'],
        );
    }
}
