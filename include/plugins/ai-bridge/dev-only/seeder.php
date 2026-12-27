<?php
// SPDX-License-Identifier: GPL-2.0-only
// osticket-ai-bridge, test stands only: creates tickets, articles and canned responses.

namespace AiBridge;

require_once __DIR__ . '/run.php';
foreach (array('faq', 'category', 'canned', 'organization', 'user', 'file', 'dynamic_forms') as $class) {
    require_once INCLUDE_DIR . "class.$class.php";
}

final class Seeder
{
    private const COLUMNS = array('department_id' => 'dept_id', 'topic_id' => 'topic_id', 'status_id' => 'status_id',
        'staff_id' => 'staff_id', 'team_id' => 'team_id');
    private Run $run;
    /** @var array<string, string> */
    private array $keys = array();

    public function seed(Input $input): array
    {
        $this->run = new Run((string) $input->raw('run_id'));
        foreach ((array) $input->raw('tickets', false) as $ticket) {
            $this->ticket($ticket);
        }
        foreach ((array) $input->raw('knowledge', false) as $article) {
            $this->article($article);
        }
        foreach ((array) $input->raw('templates', false) as $template) {
            $this->template($template);
        }
        $input->finish();
        return $this->run->describe($this->keys);
    }

    /** Direct writing, only here and only for objects made a moment ago. */
    public static function sql(string $sql, array $values = array()): void
    {
        $parts = explode('?', $sql);
        $sql = array_shift($parts);
        foreach ($parts as $i => $part) {
            $value = $values[$i];
            $sql .= ($value === null ? 'NULL' : (is_int($value) ? $value : db_input($value))) . $part;
        }
        if (!db_query($sql)) {
            error_log('ai-bridge seeding: ' . db_error());
            throw new \RuntimeException('seeding failed');
        }
    }

    public static function body(string $text, string $format): \ThreadEntryBody
    {
        return $format === 'html' ? new \HtmlThreadEntryBody($text) : new \TextThreadEntryBody(Text::escaped($text));
    }

    /** @param array<array{filename: string, mime: string, content_base64: string}> $files */
    public static function attach(\ThreadEntry $entry, array $files): void
    {
        foreach ($files as $file) {
            $stored = self::file($file);
            $entry->createAttachment(array('id' => $stored->getId(), 'name' => $file['filename'], 'inline' => false));
        }
    }

    private static function file(array $file): \AttachmentFile
    {
        $data = base64_decode($file['content_base64'], true);
        $new = array('name' => $file['filename'], 'type' => $file['mime'], 'data' => $data, 'size' => strlen($data));
        return \AttachmentFile::create($new) ?: throw new \RuntimeException('file not stored');
    }

    private static function time(string $text): int
    {
        return (new Input(array('time' => $text)))->time('time');
    }

    private function ticket(array $one): void
    {
        $email = $this->run->checkAddress($one['customer']['email'] ?? null);
        $first = $one['entries'][0];
        $errors = array();
        $ticket = \Ticket::create(array('name' => $one['customer']['name'], 'email' => $email, 'subject' => self::subject($one),
            'message' => self::body($first['body'], $first['format'] ?? 'text'), 'source' => 'API'), $errors, 'API', false, false);
        if (!$ticket) {
            throw new \RuntimeException('ticket not created');
        }
        $id = (int) $ticket->getId();
        $thread = (int) $ticket->getThreadId();
        $this->keys["ticket:$id"] = $one['key'];
        $ids = Thread::entryIds($thread);
        foreach ($one['entries'] as $i => $entry) {
            $added = $i === 0 ? \ThreadEntry::lookup($ids[0]) : $this->entry($ticket, $entry);
            self::attach($added, $entry['files'] ?? array());
            $entryId = (int) $added->getId();
            $this->keys["entry:$entryId"] = "{$one['key']}/$i";
            $time = self::time($entry['created_at']);
            self::sql('UPDATE ' . THREAD_ENTRY_TABLE . ' SET created=FROM_UNIXTIME(?), updated=FROM_UNIXTIME(?), source=? WHERE id=?',
                array($time, $time, ucfirst($one['source'] ?? 'api'), $entryId));
        }
        $this->organization((int) $ticket->getOwnerId(), $one['customer']['organization'] ?? null);
        $this->events($ticket, $thread, $one);
        $this->fields($id, $one);
        $this->columns($id, $one);
        // osTicket keeps the times of the last message and reply; here they were the time of seeding.
        self::sql('UPDATE ' . THREAD_TABLE . ' SET lastmessage=(SELECT MAX(created) FROM ' . THREAD_ENTRY_TABLE
            . " WHERE thread_id=? AND type='M'), lastresponse=(SELECT MAX(created) FROM " . THREAD_ENTRY_TABLE
            . " WHERE thread_id=? AND type='R') WHERE id=?", array($thread, $thread, $thread));
    }

    /** As osTicket itself: a mail without a subject gets one; every other way in needs a subject.
     * osTicket takes "0" for no subject too, and looks only at what is left without tags and emoji. */
    private static function subject(array $one): string
    {
        $given = trim($one['subject']);
        if (!$given && ($one['source'] ?? 'api') === 'email') {
            return '[No Subject]';
        }
        if (!trim(\Format::strip_emoticons(\Format::striptags($given)))) {
            throw ApiError::invalid('tickets.subject', 'has nothing that osTicket would keep');
        }
        return $one['subject'];
    }

    private function entry(\Ticket $ticket, array $entry): \ThreadEntry
    {
        $body = self::body($entry['body'], $entry['format'] ?? 'text');
        $staff = \Staff::objects()->filter(array('isactive' => 1))->order_by('staff_id')->first();
        $errors = array();
        $added = match ($entry['kind']) {
            'client' => $ticket->postMessage(array('userId' => $ticket->getOwnerId(), 'message' => $body), 'API', false),
            'staff' => $ticket->postReply(array('response' => $body, 'reply-to' => 'user', 'poster' => $staff,
                'staffId' => $staff->getId()), $errors, false, false),
            'internal_note' => $ticket->postNote(array('title' => 'Note', 'note' => $body), $errors, $staff, false),
        };
        return $added ?: throw new \RuntimeException('entry not created');
    }

    private function events(\Ticket $ticket, int $thread, array $one): void
    {
        self::sql('UPDATE ' . THREAD_EVENT_TABLE . ' SET timestamp=FROM_UNIXTIME(?) WHERE thread_id=?',
            array(self::time($one['created_at']), $thread));
        foreach ($one['events'] ?? array() as $event) {
            $ticket->logEvent($event['name'], array());
            $last = Db::number('SELECT MAX(id) FROM ' . THREAD_EVENT_TABLE . ' WHERE thread_id = ?', array($thread));
            self::sql('UPDATE ' . THREAD_EVENT_TABLE . ' SET timestamp=FROM_UNIXTIME(?) WHERE id=?',
                array(self::time($event['occurred_at']), $last));
        }
    }

    private function fields(int $ticketId, array $one): void
    {
        $values = $one['fields'] ?? array();
        foreach ($values as $name => $value) {
            $this->answer($ticketId, $name, $value, null);
        }
        if (isset($one['priority_id'])) {
            $name = Db::row('SELECT priority_desc FROM ' . TICKET_PRIORITY_TABLE . ' WHERE priority_id = ?', array($one['priority_id']));
            $this->answer($ticketId, 'priority', $name['priority_desc'], $one['priority_id']);
        }
        foreach ($one['field_files'] ?? array() as $name => $files) {
            $stored = array();
            foreach ($files as $file) {
                $stored[self::file($file)->getId()] = $file['filename'];
            }
            list($entry, $field) = $this->answer($ticketId, $name, json_encode($stored), null);
            foreach (array_keys($stored) as $fileId) {
                self::sql('INSERT INTO ' . ATTACHMENT_TABLE . " SET type='E', object_id=?, file_id=?, inline=0",
                    array(abs(crc32("E$field$entry")), $fileId));
            }
        }
    }

    private function answer(int $ticketId, string $name, string $value, ?int $valueId): array
    {
        $row = Db::row('SELECT e.id AS entry, f.id AS field FROM ' . FORM_ENTRY_TABLE . ' e JOIN ' . FORM_FIELD_TABLE
            . " f ON f.form_id = e.form_id WHERE e.object_type = 'T' AND e.object_id = ? AND f.name = ?", array($ticketId, $name))
            ?? throw ApiError::invalid("fields.$name", 'does not exist');
        self::sql('REPLACE INTO ' . FORM_ANSWER_TABLE . ' SET entry_id=?, field_id=?, value=?, value_id=?',
            array((int) $row['entry'], (int) $row['field'], $value, $valueId));
        return array((int) $row['entry'], (int) $row['field']);
    }

    private function columns(int $id, array $one): void
    {
        $created = self::time($one['created_at']);
        $last = max(array_map(static fn ($entry) => self::time($entry['created_at']), $one['entries']));
        self::sql('UPDATE ' . TICKET_TABLE . ' SET created=FROM_UNIXTIME(?), updated=FROM_UNIXTIME(?), lastupdate=FROM_UNIXTIME(?),'
            . ' est_duedate=NULL, source=? WHERE ticket_id=?', array($created, $last, $last, ucfirst($one['source'] ?? 'api'), $id));
        foreach (array_intersect_key(self::COLUMNS, $one) as $name => $column) {
            self::sql('UPDATE ' . TICKET_TABLE . " SET $column=? WHERE ticket_id=?", array((int) $one[$name], $id));
        }
        if (isset($one['due_at'])) {
            self::sql('UPDATE ' . TICKET_TABLE . ' SET duedate=FROM_UNIXTIME(?) WHERE ticket_id=?', array(self::time($one['due_at']), $id));
        }
        self::sql('UPDATE ' . TICKET_TABLE . ' SET closed=FROM_UNIXTIME(?) WHERE ticket_id=? AND status_id IN (SELECT id FROM '
            . TICKET_STATUS_TABLE . " WHERE state='closed')", array($last, $id));
    }

    private function organization(int $userId, ?string $name): void
    {
        if ($name === null) {
            return;
        }
        $name = $this->run->name($name);
        $find = 'SELECT id FROM ' . ORGANIZATION_TABLE . ' WHERE name = ?';
        if (!Db::number($find, array($name))) {
            self::sql('INSERT INTO ' . ORGANIZATION_TABLE . " SET name=?, manager='', status=0, domain='', created=NOW(), updated=NOW()",
                array($name));
        }
        self::sql('UPDATE ' . USER_TABLE . ' SET org_id=? WHERE id=?', array(Db::number($find, array($name)), $userId));
    }

    private function article(array $one): void
    {
        $isPublic = $one['visibility'] === 'public';
        $category = $this->run->name($isPublic ? 'public' : 'internal');
        $time = self::time($one['updated_at']);
        $find = 'SELECT category_id FROM ' . FAQ_CATEGORY_TABLE . ' WHERE name = ?';
        if (!Db::number($find, array($category))) {
            self::sql('INSERT INTO ' . FAQ_CATEGORY_TABLE . " SET name=?, ispublic=?, description='', notes='', created=FROM_UNIXTIME(?),"
                . ' updated=FROM_UNIXTIME(?)', array($category, (int) $isPublic, $time, $time));
        }
        self::sql('INSERT INTO ' . FAQ_TABLE . ' SET category_id=?, ispublished=?, question=?, answer=?, created=FROM_UNIXTIME(?),'
            . ' updated=FROM_UNIXTIME(?)', array(Db::number($find, array($category)), (int) $isPublic,
                $this->run->name($one['question']), $one['answer'], $time, $time));
        $this->keys['faq:' . Db::number('SELECT MAX(faq_id) FROM ' . FAQ_TABLE)] = $one['key'];
    }

    private function template(array $one): void
    {
        $time = self::time($one['updated_at']);
        self::sql('INSERT INTO ' . CANNED_TABLE . " SET dept_id=0, isenabled=1, title=?, response=?, lang='en_US', notes='',"
            . ' created=FROM_UNIXTIME(?), updated=FROM_UNIXTIME(?)', array($this->run->name($one['title']), $one['body'], $time, $time));
        $this->keys['canned:' . Db::number('SELECT MAX(canned_id) FROM ' . CANNED_TABLE)] = $one['key'];
    }
}
