<?php
// SPDX-License-Identifier: GPL-2.0-only
// osticket-ai-bridge: the endpoints that only read (docs/api-contract.md, section 6). Each method
// reads its parameters, refuses unknown ones and answers.

namespace AiBridge;

final class Reading
{
    private readonly Thread $thread;

    public function __construct(
        private readonly Settings $settings,
        private readonly Tickets $tickets,
        private readonly Bot $bot,
        private readonly Input $input
    ) {
        $this->thread = new Thread($bot);
    }

    /** @return array{0: int, 1: array|string} */
    public function answer(string $name, int $id): array
    {
        if ($name === 'attachment') {
            $this->input->finish();
            return array(200, Files::read($id, $this->bot, $this->settings->maxAttachmentBytes()));
        }
        $endpoints = array(
            'changes' => $this->changes(...),
            'tickets' => $this->byNumber(...),
            'search' => $this->search(...),
            'counts' => $this->counts(...),
            'ticket' => $this->ticket(...),
            'entries' => $this->entries(...),
            'version' => $this->version(...),
            'events' => $this->events(...),
            'note-marks' => $this->noteMarks(...),
            'history' => $this->history(...),
            'knowledge' => $this->knowledge(...),
            'templates' => $this->templates(...),
            'directory' => $this->directory(...),
        );
        return Endpoints::ok($endpoints[$name]($id));
    }

    private function changes(): array
    {
        $limit = $this->input->limit();
        $since = $this->input->time('since', false);
        $cursor = $this->input->has('cursor')
            ? Cursor::decode((string) $this->input->match('cursor', '[A-Za-z0-9_-]{1,300}')) : null;
        if ($cursor && $since !== null) {
            throw ApiError::invalid('since', 'cannot be used together with cursor');
        }
        $this->input->finish();
        return $this->tickets->changes($cursor, $since, $limit);
    }

    private function byNumber(): array
    {
        $number = $this->input->match('number', '[^\x00-\x1f\x7f]{1,20}');
        $this->input->finish();
        return $this->tickets->byNumber($number);
    }

    private function search(): array
    {
        $filter = new TicketFilter($this->input);
        $sort = $this->input->match('sort', 'contact_desc|contact_asc', false) ?? 'contact_desc';
        $limit = $this->input->number('limit', 20, 1, 50);
        $cursor = $this->input->match('cursor', '[A-Za-z0-9_-]{1,300}', false);
        $this->input->finish();
        $after = $cursor === null ? null : ListCursor::decode($cursor, $filter->fingerprint($sort));
        $filter->prepare();
        return (new TicketList($this->tickets, $this->bot))->page($filter, $sort, $limit, $after);
    }

    private function counts(): array
    {
        $filter = new TicketFilter($this->input);
        $this->input->finish();
        $filter->prepare();
        return (new TicketList($this->tickets, $this->bot))->counts($filter);
    }

    private function ticket(int $id): array
    {
        $limit = $this->input->limit();
        $this->input->finish();
        return $this->tickets->detail($id, $limit);
    }

    private function entries(int $id): array
    {
        $limit = $this->input->limit();
        $before = $this->input->queryNumber('before', 4294967295);
        $this->input->finish();
        $row = $this->tickets->one($id);
        $page = $this->thread->page((int) $row['thread_id'], $limit, $before);
        return array('ticket_id' => $id, 'version_token' => $row['version'], 'entries' => $page['entries'],
            'has_more' => $page['omitted'] > 0);
    }

    private function version(int $id): array
    {
        $this->input->finish();
        return $this->tickets->version($id);
    }

    private function events(int $id): array
    {
        $limit = $this->input->limit();
        $after = $this->input->queryNumber('after', 0, 0);
        $since = $this->input->time('since', false);
        $this->input->finish();
        return array('ticket_id' => $id) + $this->thread->events($this->threadOf($id), $after, $since, $limit);
    }

    private function noteMarks(int $id): array
    {
        $wanted = $this->input->match('correlation_id', Correlation::PATTERN, false);
        $this->input->finish();
        return array('ticket_id' => $id, 'notes' => $this->thread->noteMarks($this->threadOf($id), $wanted));
    }

    private function history(int $id): array
    {
        $limit = $this->input->limit();
        $this->input->finish();
        return $this->tickets->history($id, $limit);
    }

    private function knowledge(): array
    {
        $limit = $this->input->limit();
        $after = $this->input->queryNumber('after', 0, 0);
        $since = $this->input->time('since', false);
        $this->input->finish();
        return Catalog::knowledge($after, $since, $limit);
    }

    private function templates(): array
    {
        $limit = $this->input->limit();
        $after = $this->input->queryNumber('after', 0, 0);
        $this->input->finish();
        return Catalog::templates($this->bot, $after, $limit);
    }

    private function directory(): array
    {
        $this->input->finish();
        return Catalog::directory();
    }

    private function threadOf(int $id): int
    {
        return (int) $this->tickets->one($id)['thread_id'];
    }
}
