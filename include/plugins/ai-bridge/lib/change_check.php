<?php
// SPDX-License-Identifier: GPL-2.0-only
// osticket-ai-bridge: what speaks against a field change, with the rules of osTicket's staff panel.

namespace AiBridge;

final class ChangeCheck
{
    public function __construct(
        private readonly Settings $settings,
        private readonly Tickets $tickets,
        private readonly Bot $bot
    ) {
    }

    /** @param array<string, int> $to the fields that would really change */
    public function refused(\Ticket $ticket, array $row, array $to, array $set): array
    {
        $refused = array();
        foreach (array_keys($set) as $name) {
            if (!in_array(Metadata::FIELDS[$name][0], $this->settings->applyFields(), true)) {
                $refused[] = "field_not_enabled:$name";
            }
        }
        if (!$to) {
            return $refused;
        }
        $refused[] = $row['state'] === 'archived' ? 'ticket_archived' : null;
        $refused[] = Tickets::isMergedChild($row) ? 'ticket_merged' : null;
        $refused[] = $this->tickets->isLocked($row) ? 'locked' : null;
        $dept = $ticket->getDept();
        $role = $ticket->getRole($this->bot->staff);
        if (isset($to['department_id'])) {
            $refused[] = $role && $role->hasPerm(\Ticket::PERM_TRANSFER) ? null : 'no_permission';
            $dept = \Dept::lookup($to['department_id']);
            if (!$dept || !$dept->isActive()) {
                $refused[] = 'target_not_available';
                $dept = $ticket->getDept();
            } elseif (count($to) > 1) {
                // The other changes happen in the new department, with the role the bot has there.
                $role = $this->bot->staff->canAccessDept($dept) ? $this->bot->staff->getRole($dept) : null;
            }
        }
        $isClosed = $row['state'] === 'closed' && !isset($to['department_id']);
        $refused = array_merge($refused, self::assignment($to, $dept, $role, $isClosed),
            self::priority($ticket, $to, $role), self::status($ticket, $to, $role));
        return array_values(array_unique(array_filter($refused)));
    }

    private static function assignment(array $to, \Dept $dept, ?\Role $role, bool $isClosed): array
    {
        $targets = array(
            isset($to['staff_id']) ? array(\Staff::lookup($to['staff_id'])) : null,
            isset($to['team_id']) ? array(\Team::lookup($to['team_id'])) : null,
        );
        $refused = array();
        foreach (array_filter($targets) as list($target)) {
            $refused[] = $role && $role->hasPerm(\Ticket::PERM_ASSIGN) ? null : 'no_permission';
            $refused[] = $isClosed ? 'ticket_closed' : null;
            $isEmptyTeam = $target instanceof \Team && !$target->getNumMembers();
            $refused[] = $target && !$isEmptyTeam && $dept->canAssign($target) ? null : 'target_not_available';
        }
        return $refused;
    }

    private static function priority(\Ticket $ticket, array $to, ?\Role $role): array
    {
        if (!isset($to['priority_id'])) {
            return array();
        }
        $field = Fields::priority($ticket);
        return array(
            $role && $role->hasPerm(\Ticket::PERM_EDIT) && (!$field || $field->isEditableToStaff()) ? null : 'no_permission',
            $field && \Priority::lookup($to['priority_id']) ? null : 'target_not_available',
        );
    }

    private static function status(\Ticket $ticket, array $to, ?\Role $role): array
    {
        global $cfg;
        if (!isset($to['status_id'])) {
            return array();
        }
        $status = \TicketStatus::lookup($to['status_id']);
        if (!$status || !$status->isEnabled()) {
            return array('target_not_available');
        }
        if (!in_array($status->getState(), array('open', 'closed'), true)) {
            return array('status_not_allowed');
        }
        $mayClose = $role && $role->hasPerm(\Ticket::PERM_CLOSE);
        if ($status->getState() === 'open') {
            return array($mayClose || ($role && $role->hasPerm(\Ticket::PERM_CREATE)) ? null : 'no_permission');
        }
        return array(
            $mayClose ? null : 'no_permission',
            count(\Ticket::getMissingRequiredFields($ticket)) ? 'required_field_missing' : null,
            $ticket->getNumOpenTasks() ? 'open_tasks' : null,
            $cfg->requireTopicToClose() && !$ticket->getTopicId() ? 'topic_missing' : null,
        );
    }
}
