<?php
// SPDX-License-Identifier: GPL-2.0-only
// osticket-ai-bridge: the state of tickets, their version tokens, history and changes.

namespace AiBridge;

final class Tickets
{
    /** Events that say nothing about the ticket, or repeat an entry. */
    private const SILENT_EVENTS = array('viewed', 'login', 'logout', 'message', 'note');
    public const LINKED = 8;
    private const MAX_RELATED = 100;
    private const RECENT_IDS = 500;
    private const SETTLED_S = 10;
    /** A local time occurs twice when summer time ends. */
    private const CLOCK_CHANGE_S = 3610;

    public function __construct(private readonly Settings $settings, private readonly Bot $bot)
    {
    }

    /** One visible ticket; anything else is NOT_FOUND. */
    public function one(int $id): array
    {
        $this->bot->requireVisible($id);
        return $this->load(array($id))[$id] ?? throw new ApiError('NOT_FOUND');
    }

    /** @return array<int, array> rows by ticket id, with subject, priority, hold, version and changed */
    public function load(array $ids): array
    {
        $rows = Db::rows('SELECT t.ticket_id, t.ticket_pid, t.number, t.user_id, t.status_id, s.state, t.dept_id, t.sla_id,'
            . ' t.topic_id, t.staff_id, t.team_id, t.flags, t.source, t.isoverdue, t.isanswered, t.lock_id,'
            . ' UNIX_TIMESTAMP(COALESCE(t.duedate, t.est_duedate)) AS due, UNIX_TIMESTAMP(t.created) AS created,'
            . ' UNIX_TIMESTAMP(t.updated) AS updated, th.id AS thread_id, u.org_id FROM ' . TICKET_TABLE . ' t JOIN '
            . TICKET_STATUS_TABLE . ' s ON s.id = t.status_id LEFT JOIN ' . THREAD_TABLE . ' th ON th.object_id = t.ticket_id'
            . " AND th.object_type IN ('T', 'C') LEFT JOIN " . USER_TABLE . ' u ON u.id = t.user_id'
            . ' WHERE t.ticket_id IN ? ORDER BY t.ticket_id', array($ids));
        $threads = array_map(static fn ($row) => (int) $row['thread_id'], $rows);
        $entries = $this->newest('SELECT thread_id, MAX(id) AS id, UNIX_TIMESTAMP(GREATEST(MAX(created), MAX(updated)))'
            . ' AS time FROM ' . THREAD_ENTRY_TABLE . ' WHERE thread_id IN ? AND (flags & ?) = 0 GROUP BY thread_id',
            array($threads, \ThreadEntry::FLAG_HIDDEN));
        $events = $this->newest('SELECT e.thread_id, MAX(e.id) AS id, UNIX_TIMESTAMP(MAX(e.timestamp)) AS time FROM '
            . THREAD_EVENT_TABLE . ' e JOIN ' . EVENT_TABLE . ' n ON n.id = e.event_id WHERE e.thread_id IN ?'
            . ' AND n.name NOT IN ? GROUP BY e.thread_id', array($threads, self::SILENT_EVENTS));
        $hold = $this->settings->text('hold_field');
        $answers = Fields::answers('T', $ids, array_filter(array('subject', 'priority', $hold)));
        $tickets = array();
        foreach ($rows as $row) {
            $id = (int) $row['ticket_id'];
            $thread = (int) $row['thread_id'];
            $stored = (string) ($answers[$id]['subject']['value'] ?? '');
            $row['subject'] = trim(Text::decode($stored));
            $row['is_subject_cut'] = Text::fromColumn($stored, $row['subject'])[1];
            $row['priority_id'] = (int) ($answers[$id]['priority']['value_id'] ?? 0);
            $row['hold'] = $hold === '' ? null : Fields::isYes($answers[$id][$hold] ?? null);
            $row['entry_id'] = $entries[$thread]['id'] ?? 0;
            $row['event_id'] = $events[$thread]['id'] ?? 0;
            $row['changed'] = max((int) $row['created'], (int) $row['updated'],
                $entries[$thread]['time'] ?? 0, $events[$thread]['time'] ?? 0);
            $row['version'] = 'v1-' . substr(hash('sha256', json_encode(self::state($row)
                + array('entry' => $row['entry_id']), JSON_INVALID_UTF8_SUBSTITUTE)), 0, 32);
            $tickets[$id] = $row;
        }
        return $tickets;
    }

    /** The fields that matter, without osTicket's "updated": reading in the panel changes that one. */
    public static function state(array $row): array
    {
        $names = array('ticket_id', 'ticket_pid', 'user_id', 'status_id', 'dept_id', 'sla_id', 'topic_id', 'staff_id',
            'team_id', 'flags', 'isoverdue', 'isanswered', 'due', 'subject', 'priority_id', 'hold', 'event_id');
        return array_intersect_key($row, array_flip($names));
    }

    /** What a list and the ticket itself both show. */
    public static function summary(array $row): array
    {
        return array(
            'ticket_id' => (int) $row['ticket_id'],
            'number' => (string) $row['number'],
            'subject' => Text::cut($row['subject'])[0],
            'subject_truncated' => $row['is_subject_cut'],
            'state' => $row['state'],
            'status_id' => (int) $row['status_id'],
            'priority_id' => self::idOrNull($row['priority_id']),
            'department_id' => (int) $row['dept_id'],
            'staff_id' => self::idOrNull($row['staff_id']),
            'team_id' => self::idOrNull($row['team_id']),
            'due_at' => Time::orNull($row['due']),
            'is_overdue' => (bool) $row['isoverdue'],
            'created_at' => Time::text((int) $row['created']),
            'changed_at' => Time::text($row['changed']),
        );
    }

    public function version(int $id): array
    {
        $row = $this->one($id);
        return array('ticket_id' => $id, 'version_token' => $row['version'], 'changed_at' => Time::text($row['changed']));
    }

    public function detail(int $id, int $limit): array
    {
        $row = $this->one($id);
        $page = (new Thread($this->bot))->page((int) $row['thread_id'], $limit);
        $names = $this->settings->customFields();
        list($related, $omitted) = $this->related($row);
        $orgId = (int) $row['org_id'];
        list($fields, $cutFields) = Fields::split(Fields::readable('T', $id, $names));
        list($facts, $cutFacts) = Fields::split(Fields::readable('U', (int) $row['user_id'], $names)
            + Fields::readable('O', $orgId, $names));
        return array(
            'ticket' => self::summary($row) + array(
                'topic_id' => self::idOrNull($row['topic_id']),
                'sla_id' => self::idOrNull($row['sla_id']),
                'is_answered' => (bool) $row['isanswered'],
                'source' => strtolower((string) $row['source']) ?: 'other',
                'is_on_hold' => $row['hold'],
                'locked_by_other_staff' => $this->isLocked($row),
                'collaborator_count' => Db::number('SELECT COUNT(*) FROM ' . THREAD_COLLABORATOR_TABLE
                    . ' WHERE thread_id = ? AND (flags & 1) = 1', array((int) $row['thread_id'])),
                'version_token' => $row['version'],
                'related' => $related,
                'related_omitted' => $omitted,
                'custom_fields' => $fields,
                'custom_fields_truncated' => $cutFields,
                'fields_omitted' => Fields::omitted($id, array('subject', 'priority', $this->settings->text('hold_field'), ...$names)),
                'form_attachments' => Fields::files($id),
            ),
            'customer' => array(
                'user_id' => (int) $row['user_id'],
                'organization_id' => self::idOrNull($orgId),
                'is_vip' => $this->isVip((int) $row['user_id'], $orgId),
                'facts' => $facts,
                'facts_truncated' => $cutFacts,
            ),
            'entries' => $page['entries'],
            'older_entries_omitted' => $page['omitted'],
        );
    }

    /** Other visible tickets of the same customer, then of the organisation, newest first. */
    public function history(int $id, int $limit): array
    {
        $row = $this->one($id);
        $userId = (int) $row['user_id'];
        list($visible, $values) = $this->bot->visible();
        $found = Db::rows('SELECT t.ticket_id, t.user_id FROM ' . TICKET_TABLE . ' t JOIN ' . TICKET_STATUS_TABLE
            . ' s ON s.id = t.status_id JOIN ' . USER_TABLE . ' u ON u.id = t.user_id WHERE t.ticket_id <> ?'
            . " AND (t.user_id = ? OR (u.org_id = ? AND u.org_id > 0)) AND $visible"
            . ' ORDER BY (t.user_id = ?) DESC, t.created DESC, t.ticket_id DESC LIMIT ?',
            array($id, $userId, (int) $row['org_id'], ...$values, ...array($userId, $limit + 1)));
        $ids = array_map(static fn ($one) => (int) $one['ticket_id'], array_slice($found, 0, $limit));
        $tickets = $this->load($ids);
        $items = array();
        foreach ($ids as $other) {
            $one = $tickets[$other];
            $items[] = array(
                'ticket_id' => $other,
                'number' => (string) $one['number'],
                'subject' => Text::cut($one['subject'])[0],
                'subject_truncated' => $one['is_subject_cut'],
                'state' => $one['state'],
                'status_id' => (int) $one['status_id'],
                'same_customer' => (int) $one['user_id'] === $userId,
                'created_at' => Time::text((int) $one['created']),
                'changed_at' => Time::text($one['changed']),
            );
        }
        return array('ticket_id' => $id, 'items' => $items, 'has_more' => count($found) > $limit);
    }

    public function byNumber(string $number): array
    {
        list($visible, $values) = $this->bot->visible();
        $rows = Db::rows('SELECT t.ticket_id, t.number FROM ' . TICKET_TABLE . ' t JOIN ' . TICKET_STATUS_TABLE
            . " s ON s.id = t.status_id WHERE t.number = ? AND $visible"
            . ' ORDER BY t.ticket_id LIMIT 100', array($number, ...$values));
        return array('items' => array_map(static fn ($row) => array(
            'ticket_id' => (int) $row['ticket_id'], 'number' => (string) $row['number']), $rows));
    }

    public function changes(?Cursor $cursor, ?int $since, int $limit): array
    {
        $cursor = $cursor ? self::afterRestore($cursor) : new Cursor(self::startAt($since), array(0, 0, 0), 0);
        if ($cursor->next === array(0, 0, 0)) {
            $cursor = new Cursor($cursor->from, self::settled(), $cursor->afterTicket);
        }
        list($changed, $changedValues) = self::changedSince($cursor->from);
        list($visible, $values) = $this->bot->visible();
        $ids = Db::ids('SELECT t.ticket_id FROM ' . TICKET_TABLE . ' t JOIN ' . TICKET_STATUS_TABLE . ' s ON s.id = t.status_id'
            . " WHERE t.ticket_id > ? AND $changed AND $visible ORDER BY t.ticket_id LIMIT ?",
            array($cursor->afterTicket, ...$changedValues, ...$values, ...array($limit + 1)));
        $more = count($ids) > $limit;
        $ids = array_slice($ids, 0, $limit);
        $items = array();
        foreach ($this->load($ids) as $id => $row) {
            $items[] = array('ticket_id' => $id, 'changed_at' => Time::text($row['changed']),
                'version_token' => $row['version']);
        }
        $next = $more ? new Cursor($cursor->from, $cursor->next, end($ids)) : new Cursor($cursor->next, array(0, 0, 0), 0);
        return array('items' => $items, 'next_cursor' => $next->encode(), 'has_more' => $more);
    }

    public static function isMergedChild(array $row): bool
    {
        return (int) $row['ticket_pid'] > 0 && !((int) $row['flags'] & self::LINKED);
    }

    public function isLocked(array $row): bool
    {
        return (int) $row['lock_id'] > 0 && Db::number('SELECT COUNT(*) FROM ' . LOCK_TABLE
            . ' WHERE lock_id = ? AND expire > NOW() AND staff_id <> ?', array((int) $row['lock_id'], $this->bot->id())) > 0;
    }

    public static function idOrNull(mixed $id): ?int
    {
        return (int) $id > 0 ? (int) $id : null;
    }

    /** @return array{0: array, 1: int} related tickets that the bot may see, and how many were left out */
    private function related(array $row): array
    {
        $found = array();
        if ((int) $row['ticket_pid'] > 0) {
            $found[(int) $row['ticket_pid']] = self::isMergedChild($row) ? 'merged_into' : 'linked';
        }
        $children = Db::rows('SELECT ticket_id, ticket_pid, flags FROM ' . TICKET_TABLE . ' WHERE ticket_pid = ?'
            . ' ORDER BY ticket_id DESC', array((int) $row['ticket_id']));
        foreach ($children as $child) {
            $found[(int) $child['ticket_id']] = self::isMergedChild($child) ? 'merged_from' : 'linked';
        }
        $visible = array_flip($this->bot->visibleOf(array_keys($found)));
        $related = array();
        foreach (array_intersect_key($found, $visible) as $id => $relation) {
            $related[] = array('ticket_id' => $id, 'relation' => $relation);
        }
        return array(array_slice($related, 0, self::MAX_RELATED), max(0, count($related) - self::MAX_RELATED));
    }

    private function isVip(int $userId, int $orgId): ?bool
    {
        $name = $this->settings->text('vip_field');
        if ($name === '') {
            return null;
        }
        $user = Fields::answers('U', array($userId), array($name))[$userId][$name] ?? null;
        $org = $orgId ? (Fields::answers('O', array($orgId), array($name))[$orgId][$name] ?? null) : null;
        return Fields::isYes($user) || Fields::isYes($org);
    }

    private function newest(string $select, array $values): array
    {
        $newest = array();
        foreach (Db::rows($select, $values) as $row) {
            $newest[(int) $row['thread_id']] = array('id' => (int) $row['id'], 'time' => (int) $row['time']);
        }
        return $newest;
    }

    /** @return array{0: string, 1: array} condition for tickets with something new after a position */
    private static function changedSince(array $from): array
    {
        list($entry, $event, $time) = $from;
        if ($from === array(0, 0, 0)) {
            return array('1 = 1', array());
        }
        $overlap = self::clockOffset($time - 7200) === self::clockOffset(Time::now()) ? 0 : self::CLOCK_CHANGE_S;
        return array('(t.updated >= FROM_UNIXTIME(?) OR t.ticket_id IN (SELECT th.object_id FROM ' . THREAD_ENTRY_TABLE
            . ' e JOIN ' . THREAD_TABLE . " th ON th.id = e.thread_id WHERE e.id > ? AND th.object_type IN ('T', 'C'))"
            . ' OR t.ticket_id IN (SELECT th.object_id FROM ' . THREAD_EVENT_TABLE . ' e JOIN ' . THREAD_TABLE
            . " th ON th.id = e.thread_id WHERE e.id > ? AND th.object_type IN ('T', 'C')))",
            array(max(0, $time - $overlap), $entry, $event));
    }

    /**
     * Where the next sweep starts: before everything written in the last seconds, because a row with
     * a smaller id can become visible after one with a bigger id.
     *
     * @return int[]
     */
    private static function settled(): array
    {
        return array(
            self::settledId(THREAD_ENTRY_TABLE, 'GREATEST(created, updated)'),
            self::settledId(THREAD_EVENT_TABLE, 'timestamp'),
            Time::now() - self::SETTLED_S,
        );
    }

    /** The last old row below every fresh one. A row that is not visible yet can only be above it. */
    private static function settledId(string $table, string $time): int
    {
        $rows = Db::rows("SELECT id, $time > NOW() - INTERVAL ? SECOND AS fresh FROM $table ORDER BY id DESC LIMIT ?",
            array(self::SETTLED_S, self::RECENT_IDS));
        $settled = null;
        foreach ($rows as $row) {
            $settled = $row['fresh'] ? null : ($settled ?? (int) $row['id']);
        }
        return $settled ?? ($rows ? (int) end($rows)['id'] - 1 : 0);
    }

    private static function startAt(?int $since): array
    {
        if ($since === null || $since === 0) {
            return array(0, 0, 0);
        }
        return array(
            self::lastBefore(THREAD_ENTRY_TABLE, 'GREATEST(created, updated)', $since),
            self::lastBefore(THREAD_EVENT_TABLE, 'timestamp', $since),
            $since,
        );
    }

    private static function lastBefore(string $table, string $time, int $since): int
    {
        $first = Db::number("SELECT MIN(id) FROM $table WHERE $time >= FROM_UNIXTIME(?)", array($since));
        return $first > 0 ? $first - 1 : Db::number("SELECT MAX(id) FROM $table");
    }

    /** After restoring an older database the ids start again; then everything is read once more. */
    private static function afterRestore(Cursor $cursor): Cursor
    {
        $isNewer = $cursor->from[0] > Db::number('SELECT MAX(id) FROM ' . THREAD_ENTRY_TABLE)
            || $cursor->from[1] > Db::number('SELECT MAX(id) FROM ' . THREAD_EVENT_TABLE);
        return $isNewer ? new Cursor(array(0, 0, 0), array(0, 0, 0), 0) : $cursor;
    }

    /** Seconds between the database's local time and UTC at a moment. */
    private static function clockOffset(int $time): int
    {
        $time = max(86400, $time);
        return Db::number("SELECT TIMESTAMPDIFF(SECOND, '1970-01-01 00:00:00', FROM_UNIXTIME(?)) - ?", array($time, $time));
    }
}
