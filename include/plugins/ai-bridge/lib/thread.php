<?php
// SPDX-License-Identifier: GPL-2.0-only
// osticket-ai-bridge: entries, events and correlation ids of a ticket.

namespace AiBridge;

final class Thread
{
    private const KINDS = array('M' => 'client', 'R' => 'staff', 'N' => 'internal_note');
    private const CHANNELS = array('email', 'web', 'phone', 'api');
    private const FLAG_CHILD = 1024;
    private const MAX_PAGE_BYTES = 900000;
    private const EVENT_TYPES = array(
        'closed' => array('status_change', 'status'),
        'reopened' => array('status_change', 'status'),
        'assigned' => array('assignment_change', null),
        'released' => array('assignment_change', null),
        'transferred' => array('department_transfer', 'department'),
    );

    public function __construct(private readonly Bot $bot)
    {
    }

    /**
     * The newest entries, or those below an id, oldest first.
     *
     * @return array{entries: array, omitted: int}
     */
    public function page(int $threadId, int $limit, int $before = PHP_INT_MAX): array
    {
        $rows = Db::rows('SELECT e.id, e.type, e.flags, e.staff_id, e.user_id, e.poster, e.source, e.body, e.format,'
            . ' UNIX_TIMESTAMP(e.created) AS created, UNIX_TIMESTAMP(e.updated) AS updated FROM ' . THREAD_ENTRY_TABLE
            . ' e WHERE e.thread_id = ? AND (e.flags & ?) = 0 AND e.type IN ? AND e.id < ? ORDER BY e.id DESC LIMIT ?',
            array($threadId, \ThreadEntry::FLAG_HIDDEN, array_keys(self::KINDS), $before, $limit));
        $ids = array_map(static fn ($row) => (int) $row['id'], $rows);
        $files = Files::ofEntries($ids);
        $auto = AutoKind::ofEntries($rows);
        $origins = $this->origins($rows);
        $entries = array();
        $bytes = 0;
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $entry = $this->entry($row) + array(
                'is_auto_reply' => AutoKind::isMail($auto[$id] ?? null),
                'auto_kind' => $auto[$id] ?? null,
                'origin_ticket_id' => $origins[$id] ?? null,
                'attachments' => $files[$id] ?? array(),
            );
            $bytes += strlen($entry['body']);
            if ($entries && $bytes > self::MAX_PAGE_BYTES) {
                break;
            }
            $entries[] = $entry;
        }
        $all = Db::number('SELECT COUNT(*) FROM ' . THREAD_ENTRY_TABLE . ' e WHERE e.thread_id = ? AND (e.flags & ?) = 0'
            . ' AND e.type IN ? AND e.id < ?', array($threadId, \ThreadEntry::FLAG_HIDDEN, array_keys(self::KINDS), $before));
        return array('entries' => array_reverse($entries), 'omitted' => max(0, $all - count($entries)));
    }

    /** @return int[] ids of all visible entries */
    public static function entryIds(int $threadId): array
    {
        return Db::ids('SELECT id FROM ' . THREAD_ENTRY_TABLE . ' WHERE thread_id = ? AND (flags & ?) = 0 ORDER BY id',
            array($threadId, \ThreadEntry::FLAG_HIDDEN));
    }

    /** @return array<int, array{note_id: int, correlation_id: string, created_at: string}> */
    public function noteMarks(int $threadId, ?string $wanted = null): array
    {
        $rows = Db::rows('SELECT id, body, format, UNIX_TIMESTAMP(created) AS created FROM ' . THREAD_ENTRY_TABLE
            . " WHERE thread_id = ? AND type = 'N' AND staff_id = ? AND (flags & ?) = 0 AND body LIKE ? ORDER BY id",
            array($threadId, $this->bot->id(), \ThreadEntry::FLAG_HIDDEN, '%[ref:%'));
        $marks = array();
        foreach ($rows as $row) {
            $id = Correlation::split(Text::fromStored($row['body'], $row['format']))[1];
            if ($id !== null && ($wanted === null || $wanted === $id)) {
                $marks[] = array('note_id' => (int) $row['id'], 'correlation_id' => $id,
                    'created_at' => Time::text((int) $row['created']));
            }
        }
        return $marks;
    }

    public function events(int $threadId, int $after, ?int $since, int $limit): array
    {
        $rows = Db::rows('SELECT e.id, n.name, e.data, e.dept_id, e.uid, e.uid_type, UNIX_TIMESTAMP(e.timestamp) AS time FROM '
            . THREAD_EVENT_TABLE . ' e JOIN ' . EVENT_TABLE . ' n ON n.id = e.event_id WHERE e.thread_id = ? AND e.id > ?'
            . ' AND e.timestamp >= FROM_UNIXTIME(?) ORDER BY e.id LIMIT ?',
            array($threadId, $after, max(86400, (int) $since), $limit + 1));
        $priorityFields = Db::ids('SELECT id FROM ' . FORM_FIELD_TABLE . " WHERE name = 'priority' OR type = 'priority'");
        $events = array();
        foreach (array_slice($rows, 0, $limit) as $row) {
            $events[] = $this->event($row, $priorityFields);
        }
        return array('events' => $events, 'has_more' => count($rows) > $limit);
    }

    /** The stored text; osTicket moves a very long one to a file. */
    public static function body(array $row): string
    {
        return self::wholeBody($row)[0];
    }

    /**
     * osTicket itself stores "-" for an empty message, so an entry without text and file has lost its text.
     *
     * @return array{0: string, 1: bool} the text, and whether all of it was found
     */
    private static function wholeBody(array $row): array
    {
        list($body, $isComplete) = array((string) $row['body'], true);
        if ($body === '') {
            list($body, $isComplete) = Files::longText((int) $row['id']);
        }
        return array(Text::fromStored($body, (string) $row['format']), $isComplete);
    }

    private function entry(array $row): array
    {
        $isBot = (int) $row['staff_id'] === $this->bot->id();
        list($stored, $isComplete) = self::wholeBody($row);
        list($text, $correlation) = $isBot && $row['type'] === 'N' ? Correlation::split($stored) : array($stored, null);
        list($text, $isCut) = Text::cut($text);
        $isEdited = ((int) $row['flags'] & \ThreadEntry::FLAG_EDITED) !== 0;
        $channel = strtolower((string) $row['source']);
        return array(
            'entry_id' => (int) $row['id'],
            'kind' => self::KINDS[$row['type']],
            'channel' => in_array($channel, self::CHANNELS, true) ? $channel : 'other',
            'author' => self::person((int) $row['staff_id'], (int) $row['user_id']),
            'body' => $text,
            'body_truncated' => $isCut || !$isComplete,
            'created_at' => Time::text((int) $row['created']),
            'edited_at' => $isEdited ? Time::orNull($row['updated']) : null,
            'is_bot' => $isBot,
            'correlation_id' => $correlation,
        );
    }

    private static function person(int $staffId, int $userId): array
    {
        if ($staffId > 0) {
            return array('type' => 'staff', 'id' => $staffId);
        }
        return $userId > 0 ? array('type' => 'user', 'id' => $userId) : array('type' => 'system', 'id' => null);
    }

    /** @return array<int, int> for entries that came from a merged ticket: that ticket, if visible */
    private function origins(array $rows): array
    {
        $moved = array();
        foreach ($rows as $row) {
            if ((int) $row['flags'] & self::FLAG_CHILD) {
                $moved[] = (int) $row['id'];
            }
        }
        if (!$moved) {
            return array();
        }
        $threads = array();
        foreach (Db::rows('SELECT thread_entry_id, data FROM ' . THREAD_ENTRY_MERGE_TABLE . ' WHERE thread_entry_id IN ?',
            array($moved)) as $row) {
            $threads[(int) $row['thread_entry_id']] = (int) (json_decode((string) $row['data'], true)['thread'] ?? 0);
        }
        $tickets = array();
        foreach (Db::rows('SELECT id, object_id FROM ' . THREAD_TABLE . " WHERE id IN ? AND object_type IN ('T', 'C')",
            array(array_values($threads))) as $row) {
            $tickets[(int) $row['id']] = (int) $row['object_id'];
        }
        $visible = $this->bot->visibleOf(array_values($tickets));
        $origins = array_map(static fn ($thread) => $tickets[$thread] ?? 0, $threads);
        return array_filter($origins, static fn ($ticket) => in_array($ticket, $visible, true));
    }

    private function event(array $row, array $priorityFields): array
    {
        $data = (array) json_decode((string) $row['data'], true);
        list($type, $field, $old, $new) = self::meaning($row, $data, $priorityFields);
        $isStaff = $row['uid_type'] === 'S';
        $uid = (int) $row['uid'];
        return array(
            'event_id' => (int) $row['id'], 'type' => $type, 'name' => (string) $row['name'], 'field' => $field,
            'old_value' => $old, 'new_value' => $new,
            'actor' => self::person($isStaff ? $uid : 0, $row['uid_type'] === 'U' ? $uid : 0),
            'is_bot' => $isStaff && $uid === $this->bot->id(),
            'occurred_at' => Time::text((int) $row['time']),
        );
    }

    /**
     * Type, field, old and new value. Names of people and texts of fields are not returned, only ids.
     *
     * @return array{0: string, 1: ?string, 2: ?string, 3: ?string}
     */
    private static function meaning(array $row, array $data, array $priorityFields): array
    {
        if ($row['name'] === 'edited') {
            return self::edited($data, $priorityFields);
        }
        list($type, $field) = self::EVENT_TYPES[$row['name']] ?? array('other', null);
        if ($type === 'assignment_change') {
            list($field, $new) = self::assignee($data, (int) $row['uid']);
            return array($type, $field, null, $new);
        }
        $new = match ($field) {
            'status' => (int) ((array) ($data['status'] ?? 0))[0],
            'department' => (int) $row['dept_id'],
            default => 0,
        };
        return array($type, $field, null, $new > 0 ? (string) $new : null);
    }

    /** osTicket has one event for all fields, and for a new status that neither closes nor reopens. */
    private static function edited(array $data, array $priorityFields): array
    {
        if (is_numeric($data['status'] ?? null)) {
            return array('status_change', 'status', null, (string) (int) $data['status']);
        }
        $changes = (array) ($data['fields'] ?? array());
        foreach (array_intersect(array_keys($changes), $priorityFields) as $id) {
            return array('priority_change', 'priority', self::choiceId($changes[$id][0] ?? null),
                self::choiceId($changes[$id][1] ?? null));
        }
        return array('other', null, null, null);
    }

    /** @return array{0: ?string, 1: ?string} "staff" or "team", and the id */
    private static function assignee(array $data, int $actor): array
    {
        if (!empty($data['claim'])) {
            return array('staff', $actor > 0 ? (string) $actor : null);
        }
        foreach (array('staff', 'team') as $kind) {
            if (isset($data[$kind])) {
                $id = (int) (is_array($data[$kind]) ? ($data[$kind][0] ?? 0) : $data[$kind]);
                return array($kind, $id > 0 ? (string) $id : null);
            }
        }
        return array(null, null);
    }

    private static function choiceId(mixed $value): ?string
    {
        $id = is_array($value) ? ($value[1] ?? null) : null;
        return is_numeric($id) ? (string) (int) $id : null;
    }
}
