<?php
// SPDX-License-Identifier: GPL-2.0-only
// osticket-ai-bridge: the staff account the bridge works as, and which tickets it may see.

namespace AiBridge;

final class Bot
{
    private function __construct(public readonly \Staff $staff)
    {
    }

    public static function find(Settings $settings): ?self
    {
        $id = (int) $settings->text('bot_staff_id');
        $staff = $id > 0 ? \Staff::lookup($id) : null;
        return $staff && $staff->isActive() ? new self($staff) : null;
    }

    public function id(): int
    {
        return (int) $this->staff->getId();
    }

    /**
     * SQL condition for tickets the bot may see, for a ticket "t" joined with its status "s". It is
     * the rule of osTicket's Ticket::checkStaffPerm: department, open assignment or referral.
     *
     * @return array{0: string, 1: array}
     */
    public function visible(): array
    {
        $depts = array_map('intval', $this->staff->getDepts());
        $teams = array_map('intval', array_filter($this->staff->getTeams()));
        $byDept = $this->staff->isAccessLimited() ? array() : $depts;
        $sql = "(s.state <> 'deleted' AND (t.dept_id IN ? OR (s.state = 'open' AND (t.staff_id = ? OR t.team_id IN ?))"
            . ' OR EXISTS (SELECT 1 FROM ' . THREAD_REFERRAL_TABLE . ' r JOIN ' . THREAD_TABLE . ' rt'
            . " ON rt.id = r.thread_id WHERE rt.object_id = t.ticket_id AND rt.object_type IN ('T', 'C')"
            . " AND ((r.object_type = 'S' AND r.object_id = ?) OR (r.object_type = 'D' AND r.object_id IN ?)"
            . " OR (r.object_type = 'E' AND r.object_id IN ?)))))";
        return array($sql, array($byDept, $this->id(), $teams, $this->id(), $depts, $teams));
    }

    /** @return int[] those of the given tickets that the bot may see */
    public function visibleOf(array $ticketIds): array
    {
        list($sql, $values) = $this->visible();
        return Db::ids('SELECT t.ticket_id FROM ' . TICKET_TABLE . ' t JOIN ' . TICKET_STATUS_TABLE
            . " s ON s.id = t.status_id WHERE t.ticket_id IN ? AND $sql", array($ticketIds, ...$values));
    }

    /** osTicket's own object, checked by osTicket's own rule. For writing and rights. */
    public function ticket(int $id): \Ticket
    {
        $ticket = $this->visibleOf(array($id)) ? \Ticket::lookup($id) : null;
        if (!$ticket || !$ticket->checkStaffPerm($this->staff)) {
            throw new ApiError('NOT_FOUND');
        }
        return $ticket;
    }

    public function requireVisible(int $ticketId): void
    {
        if (!$this->visibleOf(array($ticketId))) {
            throw new ApiError('NOT_FOUND');
        }
    }

    public function canDelete(): bool
    {
        foreach ($this->staff->getRoles() as $role) {
            if ($role && $role->hasPerm(\Ticket::PERM_DELETE)) {
                return true;
            }
        }
        return false;
    }

    /** osTicket takes the acting person from this global: events, alerts and permission checks. */
    public function act(callable $work): mixed
    {
        global $thisstaff;
        $before = $thisstaff;
        $thisstaff = $this->staff;
        try {
            return $work();
        } finally {
            $thisstaff = $before;
        }
    }
}
