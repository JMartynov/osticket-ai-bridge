<?php
// SPDX-License-Identifier: GPL-2.0-only
// osticket-ai-bridge: field changes that a person approved, and their dry run.

namespace AiBridge;

final class Metadata
{
    /** Name in the request => setting, column. In the order in which changes are made. */
    public const FIELDS = array(
        'department_id' => array('department', 'dept_id'),
        'team_id' => array('team', 'team_id'),
        'staff_id' => array('staff', 'staff_id'),
        'priority_id' => array('priority', 'priority_id'),
        'status_id' => array('status', 'status_id'),
    );

    public function __construct(
        private readonly Settings $settings,
        private readonly Tickets $tickets,
        private readonly Bot $bot,
        private readonly string $key
    ) {
    }

    public function change(int $ticketId, Input $input): array
    {
        $isDryRun = $input->match('mode', 'dry_run|apply') === 'dry_run';
        if (!$isDryRun) {
            $this->requireSwitchedOn();
        }
        $asked = $this->asked($input, $isDryRun);
        $this->bot->requireVisible($ticketId);
        return Db::withTicketLock($ticketId, fn () => $this->changeLocked($ticketId, $asked));
    }

    /** @return array{isDryRun: bool, expected: string, set: array, from: ?array, notAfter: ?int} */
    private function asked(Input $input, bool $isDryRun): array
    {
        $names = array_keys(self::FIELDS);
        $isWithoutOld = $isDryRun && !$input->has('expected_from');
        $asked = array(
            'isDryRun' => $isDryRun,
            'expected' => $input->match('expected_version', 'v1-[0-9a-f]{16,64}'),
            'set' => $input->idMap('set', $names, false),
            'from' => $isWithoutOld ? null : $input->idMap('expected_from', $names, true),
            'notAfter' => $input->time('not_after', !$isDryRun),
        );
        $input->match('correlation_id', Correlation::PATTERN);
        $input->finish();
        $from = $asked['from'] ?? $asked['set'];
        if (array_diff_key($asked['set'], $from) || array_diff_key($from, $asked['set'])) {
            throw ApiError::invalid('expected_from', 'must have exactly the fields of set');
        }
        return $asked;
    }

    private function changeLocked(int $ticketId, array $asked): array
    {
        $set = $asked['set'];
        $row = $this->tickets->one($ticketId);
        $now = self::values($row, $set);
        if ($row['version'] !== $asked['expected'] || ($asked['from'] ?? $now) != $now) {
            throw new ApiError('STALE_CONTEXT');
        }
        $ticket = $this->bot->ticket($ticketId);
        $changes = self::changes($row, $set);
        $refused = (new ChangeCheck($this->settings, $this->tickets, $this->bot))
            ->refused($ticket, $row, array_column($changes, 'to', 'field'), $set);
        $names = $this->staffNames($row, $set);
        $version = $row['version'];
        if (!$asked['isDryRun']) {
            self::requireAllowed($refused, $asked['notAfter']);
            if ($changes) {
                Write::check(fn () => $this->bot->act(fn () => $this->apply($ticket, $set)));
                // Not one(): after a transfer the bot may no longer see the ticket.
                $version = Write::check(fn () => $this->verified($ticketId, $set));
            }
        }
        return array('ticket_id' => $ticketId, 'dry_run' => $asked['isDryRun'], 'changes' => $changes,
            'refused' => $refused, 'staff_names' => (object) $names, 'new_version' => $version);
    }

    private static function requireAllowed(array $refused, int $notAfter): void
    {
        if (Time::now() > $notAfter) {
            $refused[] = 'approval_expired';
        }
        if ($refused) {
            throw new ApiError('ACTION_NOT_POSSIBLE', $refused);
        }
    }

    private function requireSwitchedOn(): void
    {
        if ($this->key !== Keys::ACTION) {
            throw new ApiError('KEY_NOT_ALLOWED');
        }
        if (!$this->settings->applyFields()) {
            throw new ApiError('FEATURE_DISABLED');
        }
    }

    /** @return array<string, ?int> current values of the fields in $set */
    private static function values(array $row, array $set): array
    {
        $values = array();
        foreach (array_keys($set) as $name) {
            $values[$name] = Tickets::idOrNull($row[self::FIELDS[$name][1]]);
        }
        return $values;
    }

    private static function changes(array $row, array $set): array
    {
        $changes = array();
        foreach (array_intersect(array_keys(self::FIELDS), array_keys($set)) as $name) {
            $now = Tickets::idOrNull($row[self::FIELDS[$name][1]]);
            if ($now !== $set[$name]) {
                $changes[] = array('field' => $name, 'from' => $now, 'to' => $set[$name]);
            }
        }
        return $changes;
    }

    /** Each step looks at the ticket again: a transfer can reopen it or remove its assignee. */
    private function apply(\Ticket $ticket, array $set): void
    {
        $steps = array(
            'department_id' => array(fn () => $ticket->getDeptId(), fn ($id) => self::transfer($ticket, $id)),
            'team_id' => array(fn () => $ticket->getTeamId(), fn ($id) => self::assign($ticket, "t$id")),
            'staff_id' => array(fn () => $ticket->getStaffId(), fn ($id) => self::assign($ticket, "s$id")),
            'priority_id' => array(fn () => 0, fn ($id) => self::setPriority($ticket, $id)),
            'status_id' => array(fn () => $ticket->getStatusId(), fn ($id) => self::setStatus($ticket, $id)),
        );
        foreach (array_intersect_key($steps, $set) as $name => list($current, $change)) {
            if ((int) $current() !== $set[$name] && !$change($set[$name])) {
                throw new \RuntimeException("osTicket refused $name");
            }
        }
    }

    private static function transfer(\Ticket $ticket, int $deptId): bool
    {
        $errors = array();
        $form = new \TransferForm(array('dept' => $deptId));
        return $form->isValid() && $ticket->transfer($form, $errors);
    }

    private static function assign(\Ticket $ticket, string $assignee): bool
    {
        $errors = array();
        $form = new \AssignmentForm(array('assignee' => $assignee));
        return $form->isValid() && $ticket->assign($form, $errors);
    }

    private static function setPriority(\Ticket $ticket, int $id): bool
    {
        $field = Fields::priority($ticket);
        $answer = $field->answer;
        if ($answer && (int) $answer->getIdValue() === $id) {
            return true;
        }
        $errors = array();
        // By its plain name: the generated name changes when the field gets its form.
        $form = $field->getEditForm(array('priority' => $id));
        // osTicket would empty the field if the form did not find the value.
        $new = $field->getChanges()[1] ?? null;
        if (!is_array($new) || (int) $new[1] !== $id) {
            return false;
        }
        return $form->isValid() && $ticket->updateField($form, $errors) && !$errors;
    }

    /** The fourth argument keeps osTicket from writing the bot into the ticket as its agent. */
    private static function setStatus(\Ticket $ticket, int $id): bool
    {
        $errors = array();
        return (bool) $ticket->setStatus($id, '', $errors, false);
    }

    private function verified(int $ticketId, array $set): string
    {
        $row = $this->tickets->load(array($ticketId))[$ticketId];
        if (self::changes($row, $set)) {
            throw new \RuntimeException('a change did not stay');
        }
        return $row['version'];
    }

    /** @return array<int, string> only for the approver's screen */
    private function staffNames(array $row, array $set): array
    {
        $names = array();
        if ($this->key === Keys::ACTION && isset($set['staff_id'])) {
            foreach (array_filter(array((int) $row['staff_id'], $set['staff_id'])) as $id) {
                $staff = \Staff::lookup($id);
                if ($staff) {
                    $names[$id] = Text::decode((string) $staff->getName());
                }
            }
        }
        return $names;
    }
}
