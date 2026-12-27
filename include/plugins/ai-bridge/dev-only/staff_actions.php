<?php
// SPDX-License-Identifier: GPL-2.0-only
// osticket-ai-bridge, test stands only: what a customer or another member of staff would do.

namespace AiBridge;

final class StaffActions
{
    /** What a mail of each kind says about itself. */
    private const MAIL_HEADERS = array(
        'auto_reply' => 'Auto-Submitted: auto-replied',
        'bulk' => 'Precedence: list',
        'bounce' => 'X-Failed-Recipients: nobody@example.test',
        'other' => 'Auto-Submitted: auto-generated',
    );

    public function customerMessage(int $ticketId, Input $input): array
    {
        $run = new Run((string) $input->raw('run_id'));
        $from = $run->checkAddress($input->raw('from'));
        $text = (string) $input->raw('text');
        $format = (string) ($input->raw('format', false) ?? 'text');
        $files = (array) $input->raw('files', false);
        $header = self::mailHeader($input);
        $input->finish();
        $ticket = $run->ticket($ticketId);
        $user = \User::lookupByEmail($from) ?? throw ApiError::invalid('from', 'is unknown');
        $entry = $ticket->postMessage(array('userId' => $user->getId(), 'poster' => (string) $user->getName(),
            'message' => Seeder::body($text, $format)), 'Email', false) ?: throw new \RuntimeException('message not stored');
        Seeder::attach($entry, $files);
        $entryId = (int) $entry->getId();
        if ($header !== null) {
            Seeder::sql('INSERT INTO ' . THREAD_ENTRY_EMAIL_TABLE . ' SET thread_entry_id=?, mid=?, headers=?',
                array($entryId, "<$entryId@{$run->id}.example.test>", $header . "\nFrom: $from\n"));
        }
        return array('ticket_id' => $ticketId, 'entry_id' => $entryId);
    }

    /** What a ticket filter does when this person opens a ticket in the panel, in their language. No mail is sent. */
    private static function cannedReply(\Ticket $ticket, \Staff $staff, int $templateId): ?\ThreadEntry
    {
        \TextDomain::configureForUser($staff);
        return $ticket->postCannedReply($templateId, null, false) ?: null;
    }

    private static function mailHeader(Input $input): ?string
    {
        $isAuto = $input->has('auto_reply') && $input->flag('auto_reply');
        $kind = $input->raw('auto_kind', false) ?? ($isAuto ? 'auto_reply' : null);
        if ($kind === null) {
            return null;
        }
        $header = is_string($kind) ? self::MAIL_HEADERS[$kind] ?? null : null;
        return $header ?? throw ApiError::invalid('auto_kind', 'is unknown');
    }

    public function act(int $ticketId, Input $input): array
    {
        global $thisstaff;
        $run = new Run((string) $input->raw('run_id'));
        $action = (string) $input->raw('action');
        $staff = \Staff::lookup($input->id('staff_id')) ?? throw ApiError::invalid('staff_id', 'is unknown');
        $given = array();
        foreach (array('text', 'entry_id', 'other_ticket_id', 'merge_type', 'email', 'template_id') as $name) {
            $given[$name] = $input->raw($name, false);
        }
        $input->finish();
        $ticket = $run->ticket($ticketId);
        $thisstaff = $staff;
        $errors = array();
        $entry = null;
        $done = match ($action) {
            'lock' => $ticket->acquireLock($staff->getId(), 10),
            'unlock' => $ticket->releaseLock($staff->getId()),
            'assign' => $ticket->assignToStaff($staff, 'assigned', false),
            'close' => $ticket->setStatus($this->status('closed'), '', $errors),
            'reopen' => $ticket->reopen(),
            'delete' => $ticket->delete(),
            'reply' => $entry = $ticket->postReply(array('response' => Seeder::body((string) $given['text'], 'text'),
                'reply-to' => 'user', 'poster' => $staff, 'staffId' => $staff->getId()), $errors, false, false),
            'canned_reply' => $entry = self::cannedReply($ticket, $staff, (int) $given['template_id']),
            'edit_entry' => $entry = $this->edit($ticket, (int) $given['entry_id'], (string) $given['text']),
            'merge_into' => $this->merge($run->ticket((int) $given['other_ticket_id']), $ticket,
                $given['merge_type'] === 'separate' ? 0 : 1),
            'link' => $this->merge($run->ticket((int) $given['other_ticket_id']), $ticket, 2),
            'add_collaborator' => $ticket->addCollaborator(\User::fromVars(array('email' => $run->checkAddress($given['email']),
                'name' => 'Second Person')), array('isactive' => 1), $errors),
            default => throw ApiError::invalid('action', 'is unknown'),
        };
        if (!$done) {
            throw new \RuntimeException("osTicket refused $action");
        }
        return array('ticket_id' => $ticketId, 'entry_id' => $entry ? (int) $entry->getId() : null);
    }

    private function status(string $state): int
    {
        return Db::number('SELECT MIN(id) FROM ' . TICKET_STATUS_TABLE . ' WHERE state = ? AND (mode & 1) = 1 AND name = ?',
            array($state, ucfirst($state)));
    }

    /** The panel's own edit function; it is not public. */
    private function edit(\Ticket $ticket, int $entryId, string $text): \ThreadEntry
    {
        require_once INCLUDE_DIR . 'class.thread_actions.php';
        if (!in_array($entryId, Thread::entryIds((int) $ticket->getThreadId()), true)) {
            throw new ApiError('NOT_FOUND');
        }
        $entry = \ThreadEntry::lookup($entryId);
        $_POST = array('title' => (string) $entry->getTitle(), 'body' => $text);
        $update = new \ReflectionMethod('TEA_EditThreadEntry', 'updateEntry');
        $update->setAccessible(true);
        return $update->invoke(new \TEA_EditThreadEntry($entry));
    }

    private function merge(\Ticket $parent, \Ticket $child, int $combine): bool
    {
        // The result of a link differs between the versions, so the caller checks the ticket.
        \Ticket::merge(array('title' => $combine === 2 ? 'link' : 'merge', 'combine' => $combine, 'participants' => 'user',
            'tids' => array($parent->getNumber(), $child->getNumber()), 'childStatusId' => $this->status('closed')));
        return Db::number('SELECT ticket_pid FROM ' . TICKET_TABLE . ' WHERE ticket_id = ?', array((int) $child->getId()))
            === (int) $parent->getId();
    }
}
