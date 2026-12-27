<?php
// SPDX-License-Identifier: GPL-2.0-only
// osticket-ai-bridge: one page of tickets, and their numbers per status.

namespace AiBridge;

final class TicketList
{
    /** For one query; an endless search must not block the helpdesk. */
    private const LIMIT_S = 5;
    /** Text searches at the same time: each one keeps the database and a PHP process busy. */
    private const PLACES = 2;
    private const EXCERPT = 2000;
    private const ORDERS = array('contact_desc' => array('<', 'DESC'), 'contact_asc' => array('>', 'ASC'));

    public function __construct(private readonly Tickets $tickets, private readonly Bot $bot)
    {
    }

    /** The number of queries is fixed, plus one or two for each long message that osTicket moved to a file. */
    public function page(TicketFilter $filter, string $sort, int $limit, ?ListCursor $after): array
    {
        list($than, $direction) = self::ORDERS[$sort];
        list($from, $values) = $filter->from($this->bot);
        $contact = TicketFilter::LAST_CONTACT;
        if ($after) {
            $from .= " AND ($contact $than CAST(? AS DATETIME) OR ($contact = CAST(? AS DATETIME) AND t.ticket_id $than ?))";
            array_push($values, $after->contact, $after->contact, $after->ticketId);
        }
        $rows = self::query($filter, "SELECT t.ticket_id, th.id AS thread_id, UNIX_TIMESTAMP($contact) AS contact,"
            . " DATE_FORMAT($contact, '%Y%m%d%H%i%s') AS position$from"
            . " ORDER BY $contact $direction, t.ticket_id $direction LIMIT ?", array(...$values, $limit + 1));
        $shown = array_slice($rows, 0, $limit);
        $hasMore = count($rows) > $limit;
        $last = end($shown);
        return array(
            'items' => $this->items($shown),
            'next_cursor' => $hasMore
                ? (new ListCursor((int) $last['position'], (int) $last['ticket_id'], $filter->fingerprint($sort)))->encode() : null,
            'has_more' => $hasMore,
            'search' => $filter->describeSearch(),
        );
    }

    public function counts(TicketFilter $filter): array
    {
        list($from, $values) = $filter->from($this->bot);
        $found = array_column(self::query($filter, "SELECT t.status_id, COUNT(DISTINCT t.ticket_id) AS number$from"
            . ' GROUP BY t.status_id', $values), 'number', 'status_id');
        $counts = array();
        foreach (Db::rows('SELECT id, state FROM ' . TICKET_STATUS_TABLE . ' WHERE state IN ? ORDER BY id',
            array(TicketFilter::STATES)) as $status) {
            $id = (int) $status['id'];
            if ($filter->wantsStatus($id, $status['state'])) {
                $counts[] = array('status_id' => $id, 'state' => $status['state'], 'count' => (int) ($found[$id] ?? 0));
            }
        }
        return array('counts' => $counts, 'total' => array_sum(array_column($counts, 'count')),
            'search' => $filter->describeSearch());
    }

    private static function query(TicketFilter $filter, string $select, array $values): array
    {
        $run = static fn () => Db::limited(self::LIMIT_S, $select, $values);
        return $filter->hasText() ? Db::withSearchPlace(self::PLACES, $run) : $run();
    }

    private function items(array $found): array
    {
        $threads = array_map(static fn ($row) => (int) $row['thread_id'], $found);
        $tickets = $this->tickets->load(array_map(static fn ($row) => (int) $row['ticket_id'], $found));
        $excerpts = self::excerpts($threads);
        $waiting = self::waiting($threads);
        $items = array();
        foreach ($found as $one) {
            $thread = (int) $one['thread_id'];
            // Between two queries a ticket can be deleted.
            if ($row = $tickets[(int) $one['ticket_id']] ?? null) {
                $items[] = Tickets::summary($row) + array(
                    'excerpt' => $excerpts[$thread] ?? '',
                    'last_contact_at' => Time::text((int) $one['contact']),
                    'waiting_since' => Time::orNull($waiting[$thread] ?? null),
                );
            }
        }
        return $items;
    }

    /** @return array<int, string> the beginning of the first customer message, by thread */
    private static function excerpts(array $threads): array
    {
        $rows = Db::rows('SELECT id, thread_id, body, format FROM ' . THREAD_ENTRY_TABLE . ' WHERE id IN (SELECT MIN(id) FROM '
            . THREAD_ENTRY_TABLE . " WHERE thread_id IN ? AND type = 'M' AND (flags & ?) = 0 GROUP BY thread_id)",
            array($threads, \ThreadEntry::FLAG_HIDDEN));
        $excerpts = array();
        foreach ($rows as $row) {
            $line = trim(preg_replace('/\s+/u', ' ', mb_scrub(Thread::body($row), 'UTF-8')));
            $excerpts[(int) $row['thread_id']] = mb_substr($line, 0, self::EXCERPT, 'UTF-8');
        }
        return $excerpts;
    }

    /** @return array<int, string> time of the first customer message after the last reply, by thread */
    private static function waiting(array $threads): array
    {
        $entries = THREAD_ENTRY_TABLE;
        return array_column(Db::rows("SELECT m.thread_id, UNIX_TIMESTAMP(MIN(m.created)) AS since FROM $entries m LEFT JOIN"
            . " (SELECT thread_id, MAX(id) AS id FROM $entries WHERE thread_id IN ? AND type = 'R' AND (flags & ?) = 0"
            . " GROUP BY thread_id) r ON r.thread_id = m.thread_id WHERE m.thread_id IN ? AND m.type = 'M'"
            . ' AND (m.flags & ?) = 0 AND m.id > COALESCE(r.id, 0) GROUP BY m.thread_id',
            array($threads, \ThreadEntry::FLAG_HIDDEN, $threads, \ThreadEntry::FLAG_HIDDEN)), 'since', 'thread_id');
    }
}
