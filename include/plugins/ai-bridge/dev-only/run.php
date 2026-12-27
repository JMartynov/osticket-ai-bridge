<?php
// SPDX-License-Identifier: GPL-2.0-only
// osticket-ai-bridge, test stands only: everything that belongs to one test run, found by its id.

namespace AiBridge;

final class Run
{
    public function __construct(public readonly string $id)
    {
        if (!preg_match('/^[a-z0-9]{8,32}\z/', $id)) {
            throw ApiError::invalid('run_id', 'has a wrong form');
        }
    }

    /** Only made-up addresses of this run, so that no mail can reach a real person. */
    public function checkAddress(mixed $address): string
    {
        if (!is_string($address) || !preg_match('/^[a-z0-9._-]+@' . $this->id . '\.example\.test\z/', $address)) {
            throw ApiError::invalid('email', 'is not an address of this run');
        }
        return $address;
    }

    public function name(string $text): string
    {
        return "[{$this->id}] $text";
    }

    /** @return int[] */
    public function userIds(): array
    {
        return Db::ids('SELECT DISTINCT user_id FROM ' . USER_EMAIL_TABLE . ' WHERE address LIKE ?',
            array("%@{$this->id}.example.test"));
    }

    /** @return int[] */
    public function ticketIds(): array
    {
        return Db::ids('SELECT ticket_id FROM ' . TICKET_TABLE . ' WHERE user_id IN ? ORDER BY ticket_id DESC',
            array($this->userIds()));
    }

    public function ticket(int $id): \Ticket
    {
        return (in_array($id, $this->ticketIds(), true) ? \Ticket::lookup($id) : null) ?? throw new ApiError('NOT_FOUND');
    }

    /** @param array<string, string> $keys "type:id" => key of the request */
    public function describe(array $keys = array()): array
    {
        $objects = array();
        foreach ($this->ids() as $type => $ids) {
            foreach ($ids as $id) {
                $objects[] = array('type' => $type, 'id' => $id, 'key' => $keys["$type:$id"] ?? null);
            }
        }
        return array('run_id' => $this->id, 'objects' => $objects);
    }

    /** Through osTicket's own functions. What they leave behind is reported, not hidden. */
    public function delete(): array
    {
        $before = $this->ids();
        foreach ($before['ticket'] as $id) {
            $ticket = \Ticket::lookup($id);
            // osTicket keeps the thread of a linked ticket that is deleted.
            if ($ticket?->hasFlag(\Ticket::FLAG_LINKED)) {
                $ticket->unlink();
            }
            $ticket?->delete();
        }
        foreach (array('faq' => 'FAQ', 'category' => 'Category', 'canned' => 'Canned', 'user' => 'User',
            'organization' => 'Organization') as $type => $class) {
            foreach ($before[$type] as $id) {
                $class::lookup($id)?->delete();
            }
        }
        // osTicket forgets the files of form fields, and removes unused files only after a day.
        Seeder::sql('DELETE FROM ' . ATTACHMENT_TABLE . " WHERE type = 'E' AND id IN (" . implode(',', array(0, ...$before['attachment'])) . ')');
        foreach ($before['file'] as $id) {
            if (!Db::number('SELECT COUNT(*) FROM ' . ATTACHMENT_TABLE . ' WHERE file_id = ?', array($id))) {
                \AttachmentFile::lookup($id)?->delete();
            }
        }
        $left = array();
        $tables = array('ticket' => array(TICKET_TABLE, 'ticket_id'), 'entry' => array(THREAD_ENTRY_TABLE, 'id'),
            'user' => array(USER_TABLE, 'id'), 'organization' => array(ORGANIZATION_TABLE, 'id'),
            'attachment' => array(ATTACHMENT_TABLE, 'id'), 'file' => array(FILE_TABLE, 'id'),
            'faq' => array(FAQ_TABLE, 'faq_id'), 'category' => array(FAQ_CATEGORY_TABLE, 'category_id'),
            'canned' => array(CANNED_TABLE, 'canned_id'));
        foreach ($tables as $type => list($table, $column)) {
            // Two runs with the same content share a file; the last one removes it.
            $own = $type === 'file' ? ' AND id NOT IN (SELECT file_id FROM ' . ATTACHMENT_TABLE . ')' : '';
            foreach (Db::ids("SELECT $column FROM $table WHERE $column IN ?$own", array($before[$type])) as $id) {
                $left[] = array('type' => $type, 'id' => $id);
            }
        }
        return array('run_id' => $this->id, 'removed' => array_sum(array_map('count', $before)) - count($left), 'left' => $left);
    }

    /** @return array<string, int[]> */
    private function ids(): array
    {
        $users = $this->userIds();
        $tickets = $this->ticketIds();
        $threads = Db::ids('SELECT id FROM ' . THREAD_TABLE . " WHERE object_type IN ('T', 'C') AND object_id IN ?", array($tickets));
        $entries = Db::ids('SELECT id FROM ' . THREAD_ENTRY_TABLE . ' WHERE thread_id IN ? ORDER BY id', array($threads));
        $inFields = array_merge(...array_map(static fn ($id) => array_column(Fields::files($id), 'attachment_id'), $tickets));
        $attachments = Db::rows('SELECT id, file_id FROM ' . ATTACHMENT_TABLE . " WHERE (type = 'H' AND object_id IN ?) OR id IN ?",
            array($entries, $inFields));
        return array(
            'ticket' => $tickets,
            'entry' => $entries,
            'event' => Db::ids('SELECT id FROM ' . THREAD_EVENT_TABLE . ' WHERE thread_id IN ? ORDER BY id', array($threads)),
            'user' => $users,
            'organization' => $this->named(ORGANIZATION_TABLE, 'id', 'name'),
            'attachment' => array_map(static fn ($row) => (int) $row['id'], $attachments),
            'file' => array_values(array_unique(array_map(static fn ($row) => (int) $row['file_id'], $attachments))),
            'category' => $this->named(FAQ_CATEGORY_TABLE, 'category_id', 'name'),
            'faq' => $this->named(FAQ_TABLE, 'faq_id', 'question'),
            'canned' => $this->named(CANNED_TABLE, 'canned_id', 'title'),
        );
    }

    private function named(string $table, string $key, string $column): array
    {
        return Db::ids("SELECT $key FROM $table WHERE $column LIKE ? ORDER BY $key", array("[{$this->id}] %"));
    }
}
