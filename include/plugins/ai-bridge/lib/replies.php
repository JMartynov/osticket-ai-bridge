<?php
// SPDX-License-Identifier: GPL-2.0-only
// osticket-ai-bridge: replies to customers after an approval (ADR-013). Off after installation.

namespace AiBridge;

final class Replies
{
    private const CONTEXT = 'c1-[0-9a-f]{16,64}';
    private const MAX_OWN_NOTES = 1000;

    public function __construct(
        private readonly Settings $settings,
        private readonly Tickets $tickets,
        private readonly Bot $bot
    ) {
    }

    public function context(int $ticketId, Input $input, string $key): array
    {
        $ownNotes = $input->ids('own_notes', self::MAX_OWN_NOTES);
        $input->finish();
        $context = $this->current($ticketId, $ownNotes);
        if ($key !== Keys::ACTION) {
            $context['display'] = array('recipient' => '', 'sender' => '', 'subject' => '');
        }
        return $context;
    }

    /** @return array{0: int, 1: array} */
    public function send(int $ticketId, Input $input): array
    {
        $asked = $this->asked($input);
        $text = $asked['text'];
        $lost = array_merge(Text::lostCharacters($text), Text::unsureCharacters($text), Text::variables($text));
        if ($lost) {
            throw new ApiError('TEXT_NOT_STORABLE', array_values(array_unique($lost)));
        }
        $this->bot->requireVisible($ticketId);
        return Db::withTicketLock($ticketId, fn () => $this->sendLocked($ticketId, $asked));
    }

    /** @return array{text: string, wanted: array, ownNotes: int[], notAfter: int, isTestOnly: bool} */
    private function asked(Input $input): array
    {
        $asked = array(
            'text' => Text::accept('text', $input->raw('text')),
            'wanted' => array(
                'recipient_id' => $input->id('recipient_id'),
                'thread_id' => $input->id('thread_id'),
                'after_entry_id' => $input->id('after_entry_id'),
                'version_token' => $input->match('expected_version', 'v1-[0-9a-f]{16,64}'),
                'context_token' => $input->match('expected_context', self::CONTEXT),
            ),
            'ownNotes' => $input->ids('own_notes', self::MAX_OWN_NOTES),
            'notAfter' => $input->time('not_after'),
            'isTestOnly' => $input->flag('test_only'),
        );
        $correlation = $input->match('correlation_id', Correlation::PATTERN);
        $input->finish();
        Log::add("reply $correlation");
        return $asked;
    }

    private function sendLocked(int $ticketId, array $asked): array
    {
        list('text' => $text, 'wanted' => $wanted) = $asked;
        $after = $wanted['after_entry_id'];
        $row = $this->tickets->one($ticketId);
        $earlier = $this->find($row, $wanted['thread_id'], $after, Text::matchHash($text));
        if ($earlier) {
            return array(200, array('already_existed' => true) + $this->result($row, $earlier, $after));
        }
        $this->requireAsApproved($ticketId, $asked);
        $ticket = $this->bot->ticket($ticketId);
        if (Time::now() > $asked['notAfter']) {
            throw new ApiError('REPLY_NOT_POSSIBLE', array('approval_expired'));
        }
        $reply = Write::once(fn () => $this->bot->act(fn () => $this->post($ticket, $text)));
        return Write::check(function () use ($row, $reply, $after, $text) {
            $entry = $this->entry((int) $reply->getId());
            $isChanged = Text::matchHash(Thread::body($entry)) !== Text::matchHash($text);
            return array(201, array('text_changed' => $isChanged) + $this->result($row, $entry, $after));
        });
    }

    private function requireAsApproved(int $ticketId, array $asked): void
    {
        $now = $this->current($ticketId, $asked['ownNotes']);
        if (array_intersect_key($now, $asked['wanted']) != $asked['wanted']) {
            throw new ApiError('STALE_CONTEXT');
        }
        if ($now['is_on_hold']) {
            throw new ApiError('REPLY_NOT_POSSIBLE', array('on_hold'));
        }
        if ($asked['isTestOnly'] && !TestMode::isOn()) {
            throw new ApiError('FEATURE_DISABLED');
        }
    }

    public function lookup(int $ticketId, Input $input): array
    {
        $threadId = $input->id('thread_id');
        $after = $input->id('after_entry_id');
        $hash = $input->match('match_hash', '[0-9a-f]{64}');
        $input->finish();
        $row = $this->tickets->one($ticketId);
        $found = $this->find($row, $threadId, $after, $hash);
        $reply = $found ? array('already_existed' => true) + $this->result($row, $found, $after) : null;
        unset($reply['new_version']);
        return array('reply' => $reply);
    }

    /** Where a reply would go now, or why there can be none. */
    private function current(int $ticketId, array $ownNotes): array
    {
        $row = $this->tickets->one($ticketId);
        $ticket = $this->bot->ticket($ticketId);
        $threadId = (int) $row['thread_id'];
        $this->refuseByState($ticket, $row);
        $recipient = $this->recipient($row);
        $sender = $this->sender($ticket);
        $subject = $this->subject($ticket);
        $entries = array_values(array_diff(Thread::entryIds($threadId), $this->ownNotes($threadId, $ownNotes)));
        $token = Secret::hash('context', array(Tickets::state($row), $entries, $recipient, $sender, $subject));
        return array(
            'ticket_id' => $ticketId,
            'thread_id' => $threadId,
            'channel' => 'email',
            'recipient_id' => $recipient['id'],
            'version_token' => $row['version'],
            'context_token' => 'c1-' . substr($token, 0, 32),
            'after_entry_id' => (int) end($entries),
            'is_on_hold' => (bool) $row['hold'],
            'test_mode' => TestMode::isOn(),
            'display' => array(
                'recipient' => self::address($recipient),
                'sender' => self::address($sender),
                'subject' => $subject,
            ),
        );
    }

    private function refuseByState(\Ticket $ticket, array $row): void
    {
        $role = $ticket->getRole($this->bot->staff);
        $collaborators = Db::number('SELECT COUNT(*) FROM ' . THREAD_COLLABORATOR_TABLE
            . ' WHERE thread_id = ? AND (flags & 1) = 1', array((int) $row['thread_id']));
        $messages = Db::number('SELECT COUNT(*) FROM ' . THREAD_ENTRY_TABLE . " WHERE thread_id = ? AND type = 'M'"
            . ' AND (flags & ?) = 0', array((int) $row['thread_id'], \ThreadEntry::FLAG_HIDDEN));
        $reasons = array_filter(array(
            'ticket_archived' => $row['state'] === 'archived',
            'ticket_merged' => Tickets::isMergedChild($row),
            'ticket_closed' => $row['state'] === 'closed',
            'locked' => $this->tickets->isLocked($row),
            'no_permission' => !$role || !$role->hasPerm(\Ticket::PERM_REPLY),
            'additional_recipients' => $collaborators > 0,
            'no_customer_message' => $messages === 0,
        ));
        if ($reasons) {
            throw new ApiError('REPLY_NOT_POSSIBLE', array_keys($reasons));
        }
    }

    /** The ticket's owner with the main address, which is the one osTicket writes to. */
    private function recipient(array $row): array
    {
        $user = Db::row('SELECT u.id, u.name, e.address FROM ' . USER_TABLE . ' u JOIN ' . USER_EMAIL_TABLE
            . ' e ON e.id = u.default_email_id WHERE u.id = ?', array((int) $row['user_id']));
        if (!$user || !filter_var($user['address'], FILTER_VALIDATE_EMAIL)) {
            throw new ApiError('REPLY_NOT_POSSIBLE', array('recipient_invalid'));
        }
        require_once INCLUDE_DIR . 'class.banlist.php';
        $account = \UserAccount::lookup(array('user_id' => (int) $user['id']));
        if (\Banlist::isBanned($user['address']) || ($account && $account->isLocked())) {
            throw new ApiError('REPLY_NOT_POSSIBLE', array('recipient_blocked'));
        }
        return array('id' => (int) $user['id'], 'name' => Text::decode($user['name']), 'address' => $user['address']);
    }

    /** The department's address and the name osTicket will put in front of it. */
    private function sender(\Ticket $ticket): array
    {
        global $cfg;
        $dept = $ticket->getDept();
        $email = $dept ? $dept->getEmail() : null;
        if (!$email || !filter_var($email->getEmail(), FILTER_VALIDATE_EMAIL)) {
            throw new ApiError('REPLY_NOT_POSSIBLE', array('no_sender_address'));
        }
        $name = (string) $email->getName();
        $kind = $this->bot->staff->getReplyFromNameType();
        if ($kind === 'mine' && !$cfg->hideStaffName()) {
            $name = (string) $this->bot->staff->getName();
        } elseif ($kind === 'dept' && $dept->isPublic()) {
            $name = (string) $dept->getName();
        }
        return array('name' => Text::decode($name), 'address' => (string) $email->getEmail());
    }

    private function subject(\Ticket $ticket): string
    {
        $group = $ticket->getDept()->getTemplate();
        $template = $group ? $group->getReplyMsgTemplate() : null;
        if (!$template) {
            throw new ApiError('REPLY_NOT_POSSIBLE', array('no_template'));
        }
        $filled = $ticket->replaceVars(array('subj' => $template->asArray()['subj']), array(
            'recipient' => $ticket->getOwner(), 'staff' => $this->bot->staff, 'poster' => $this->bot->staff,
            'signature' => ''));
        return trim(preg_replace('/\s+/u', ' ', Text::decode((string) $filled['subj'])));
    }

    /** Through osTicket's own function: to the owner only, no signature, no claim, no new status. */
    private function post(\Ticket $ticket, string $text): ?\ThreadEntry
    {
        $errors = array();
        $vars = array(
            'response' => new \TextThreadEntryBody(Text::escaped($text)),
            'reply-to' => 'user', 'ccs' => array(), 'signature' => 'none', 'reply_status_id' => 0, 'from_email_id' => 0,
            'poster' => $this->bot->staff, 'staffId' => $this->bot->id(),
        );
        return $ticket->postReply($vars, $errors, true, false);
    }

    /** @return int[] those of the given ids that are notes of the bot in this thread */
    private function ownNotes(int $threadId, array $ids): array
    {
        return Db::ids('SELECT id FROM ' . THREAD_ENTRY_TABLE . " WHERE id IN ? AND thread_id = ? AND type = 'N'"
            . ' AND staff_id = ?', array($ids, $threadId, $this->bot->id()));
    }

    private function find(array $row, int $threadId, int $after, string $hash): ?array
    {
        if ($threadId !== (int) $row['thread_id']) {
            return null;
        }
        $replies = Db::rows('SELECT id, body, format, UNIX_TIMESTAMP(created) AS created FROM ' . THREAD_ENTRY_TABLE
            . " WHERE thread_id = ? AND id > ? AND type = 'R' AND staff_id = ? ORDER BY id",
            array($threadId, $after, $this->bot->id()));
        foreach ($replies as $reply) {
            if (Text::matchHash(Thread::body($reply)) === $hash) {
                return $reply;
            }
        }
        return null;
    }

    private function entry(int $id): array
    {
        return Db::row('SELECT id, body, format, UNIX_TIMESTAMP(created) AS created FROM ' . THREAD_ENTRY_TABLE
            . ' WHERE id = ?', array($id)) ?? throw new \RuntimeException('the reply was not stored');
    }

    private function result(array $row, array $entry, int $after): array
    {
        $ticketId = (int) $row['ticket_id'];
        $crossed = Db::number('SELECT COUNT(*) FROM ' . THREAD_ENTRY_TABLE . " WHERE thread_id = ? AND type = 'M' AND id > ?"
            . ' AND (flags & ?) = 0', array((int) $row['thread_id'], $after, \ThreadEntry::FLAG_HIDDEN));
        return array(
            'entry_id' => (int) $entry['id'],
            'ticket_id' => $ticketId,
            'thread_id' => (int) $row['thread_id'],
            'created_at' => Time::text((int) $entry['created']),
            'delivery' => 'unknown',
            'already_existed' => false,
            'crossed' => $crossed > 0,
            'text_changed' => false,
            'new_version' => $this->tickets->load(array($ticketId))[$ticketId]['version'],
        );
    }

    private static function address(array $person): string
    {
        return trim($person['name']) === '' ? $person['address'] : "{$person['name']} <{$person['address']}>";
    }
}
