<?php
// SPDX-License-Identifier: GPL-2.0-only
// osticket-ai-bridge: which tickets a list, a search or the numbers per status are about. One place,
// so that they always agree (docs/api-contract.md, "Which tickets belong to the result").

namespace AiBridge;

final class TicketFilter
{
    public const STATES = array('open', 'closed', 'archived');
    /** The later of the creation, the last customer message and the last reply (E-29). */
    public const LAST_CONTACT = 'GREATEST(t.created, COALESCE(th.lastmessage, t.created), COALESCE(th.lastresponse, t.created))';
    private const MAX_IDS = 200;
    private const MAX_TEXT = 200;
    /** What every supported database can convert: 1970-01-02 to 2038-01-18. */
    private const FIRST_TIME = 86400;
    private const LAST_TIME = 2147385600;
    private const TIMES = array('created_from' => 't.created >=', 'created_to' => 't.created <',
        'contact_from' => self::LAST_CONTACT . ' >=', 'contact_to' => self::LAST_CONTACT . ' <');

    /** @var array<string, mixed> what was asked for, for the fingerprint */
    private array $asked = array();
    /** @var string[] */
    private array $conditions = array();
    private array $values = array();
    /** @var array{0: string, 1: array} a table to join, with its values */
    private array $hits = array('', array());
    private ?SearchText $search = null;

    public function __construct(private readonly Input $input)
    {
        $this->add('number', $input->match('number', '[^\x00-\x1f\x7f]{1,20}', false), 't.number = ?');
        $this->add('state', $input->match('state', implode('|', self::STATES), false), 's.state = ?');
        foreach (array('status_ids' => 't.status_id', 'department_ids' => 't.dept_id') as $name => $column) {
            $this->add($name, $this->ids($name), "$column IN ?");
        }
        $this->add('staff_id', $input->has('staff_id') ? $input->id('staff_id') : null, 't.staff_id = ?');
        $this->addMark('unassigned', 't.staff_id = 0 AND t.team_id = 0');
        $this->addMark('overdue', 't.isoverdue = 1');
        foreach (self::TIMES as $name => $comparison) {
            $this->add($name, $this->time($name), "$comparison FROM_UNIXTIME(?)");
        }
        if (isset($this->asked['staff_id'], $this->asked['unassigned'])) {
            throw ApiError::invalid('unassigned', 'cannot be used together with staff_id');
        }
        if ($input->has('text')) {
            $this->asked['text'] = Text::accept('text', $input->raw('text'));
            if (mb_strlen($this->asked['text'], 'UTF-8') > self::MAX_TEXT) {
                throw ApiError::invalid('text', 'is longer than ' . self::MAX_TEXT . ' characters');
            }
        }
    }

    /** Looks at the database for the first time, so call it after Input::finish(). */
    public function prepare(): void
    {
        if (isset($this->asked['text'])) {
            $this->search = SearchIndex::read($this->asked['text']);
            list($found, $values) = SearchIndex::hits($this->search);
            $this->hits = array(" JOIN $found hit ON hit.ticket_id = t.ticket_id", $values);
        }
    }

    /**
     * Everything after SELECT …, for a ticket "t" with its status "s" and thread "th".
     *
     * @return array{0: string, 1: array}
     */
    public function from(Bot $bot): array
    {
        list($visible, $values) = $bot->visible();
        $conditions = array($visible, ...$this->conditions);
        if (!isset($this->asked['number'])) {
            // The messages of a merged ticket are in its parent.
            $conditions[] = '(t.ticket_pid IS NULL OR t.ticket_pid = 0 OR (t.flags & ' . Tickets::LINKED . ') > 0)';
        }
        list($hits, $words) = $this->hits;
        return array(' FROM ' . TICKET_TABLE . " t$hits JOIN " . TICKET_STATUS_TABLE . ' s ON s.id = t.status_id LEFT JOIN '
            . THREAD_TABLE . " th ON th.object_id = t.ticket_id AND th.object_type IN ('T', 'C') WHERE "
            . implode(' AND ', $conditions), array(...$words, ...$values, ...$this->values));
    }

    /** Statuses that the numbers per status name, also when no ticket has them. */
    public function wantsStatus(int $id, string $state): bool
    {
        return in_array($id, $this->asked['status_ids'] ?? array($id), true) && $state === ($this->asked['state'] ?? $state);
    }

    public function fingerprint(string $sort): string
    {
        return substr(hash('sha256', json_encode(array($sort, $this->asked))), 0, 16);
    }

    public function hasText(): bool
    {
        return $this->search !== null;
    }

    public function describeSearch(): ?array
    {
        return $this->search ? SearchIndex::describe($this->search) : null;
    }

    /** @return int[]|null in a fixed order, because the order of a filter means nothing */
    private function ids(string $name): ?array
    {
        if (!$this->input->has($name)) {
            return null;
        }
        $ids = array_values(array_unique($this->input->ids($name, self::MAX_IDS)));
        sort($ids);
        return $ids ?: throw ApiError::invalid($name, 'must not be empty');
    }

    private function time(string $name): ?int
    {
        $time = $this->input->time($name, false);
        if ($time !== null && ($time < self::FIRST_TIME || $time > self::LAST_TIME)) {
            throw ApiError::invalid($name, 'must be between 1970-01-02 and 2038-01-18');
        }
        return $time;
    }

    private function add(string $name, mixed $value, string $condition): void
    {
        if ($value !== null) {
            $this->asked[$name] = $value;
            $this->conditions[] = $condition;
            $this->values[] = $value;
        }
    }

    private function addMark(string $name, string $condition): void
    {
        if ($this->input->has($name)) {
            $this->asked[$name] = $this->input->flag($name) ?: throw ApiError::invalid($name, 'can only be true');
            $this->conditions[] = $condition;
        }
    }
}
