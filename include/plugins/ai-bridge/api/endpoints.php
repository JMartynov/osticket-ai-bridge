<?php
// SPDX-License-Identifier: GPL-2.0-only
// osticket-ai-bridge: the endpoints of docs/api-contract.md, sections 6 and 7.

namespace AiBridge;

final class Endpoints
{
    private const R = array(Keys::READING);
    private const A = array(Keys::ACTION);
    private const BOTH = array(Keys::READING, Keys::ACTION);
    private const REPLIES = array('reply-context', 'replies', 'replies-lookup');

    /** Path, name, method, keys. {id} is a positive number. */
    private const ALL = array(
        array('/health', 'health', 'GET', self::BOTH),
        array('/changes', 'changes', 'GET', self::R),
        array('/tickets', 'tickets', 'GET', self::R),
        array('/tickets/search', 'search', 'POST', self::R),
        array('/tickets/search/counts', 'counts', 'POST', self::R),
        array('/tickets/{id}', 'ticket', 'GET', self::R),
        array('/tickets/{id}/entries', 'entries', 'GET', self::R),
        array('/tickets/{id}/version', 'version', 'GET', self::R),
        array('/tickets/{id}/events', 'events', 'GET', self::R),
        array('/tickets/{id}/note-marks', 'note-marks', 'GET', self::R),
        array('/tickets/{id}/history', 'history', 'GET', self::R),
        array('/attachments/{id}', 'attachment', 'GET', self::R),
        array('/knowledge', 'knowledge', 'GET', self::R),
        array('/templates', 'templates', 'GET', self::R),
        array('/directory', 'directory', 'GET', self::R),
        array('/tickets/{id}/notes', 'notes', 'POST', self::R),
        array('/tickets/{id}/metadata', 'metadata', 'POST', self::BOTH),
        array('/tickets/{id}/reply-context', 'reply-context', 'POST', self::BOTH),
        array('/tickets/{id}/replies', 'replies', 'POST', self::A),
        array('/tickets/{id}/replies/lookup', 'replies-lookup', 'POST', self::A),
    );

    public function __construct(private readonly Settings $settings, private readonly ?Bot $bot, private readonly string $key)
    {
    }

    /** @return array{0: array, 1: int} the endpoint and the id in the path */
    public static function find(string $path): array
    {
        foreach (self::ALL as list($pattern, $name, $method, $keys)) {
            $regex = '~^' . str_replace('{id}', '([1-9]\d{0,9})', $pattern) . '\z~';
            if (preg_match($regex, $path, $found)) {
                return array(array('name' => $name, 'method' => $method, 'keys' => $keys), (int) ($found[1] ?? 0));
            }
        }
        throw new ApiError('NOT_FOUND');
    }

    /**
     * @param callable $read gives the Input; not called before the feature is known to be on
     * @return array{0: int, 1: array|string}
     */
    public function call(string $name, int $id, callable $read): array
    {
        if ($name === 'health') {
            $read()->finish();
            return self::ok($this->health());
        }
        $bot = $this->bot ?? throw new ApiError('FEATURE_DISABLED');
        if (in_array($name, self::REPLIES, true) && !$this->settings->repliesOn()) {
            throw new ApiError('FEATURE_DISABLED');
        }
        $input = $read();
        $tickets = new Tickets($this->settings, $bot);
        $replies = new Replies($this->settings, $tickets, $bot);
        return match ($name) {
            'notes' => self::with((new Notes($tickets, $bot))->add($id, $input)),
            'metadata' => self::ok((new Metadata($this->settings, $tickets, $bot, $this->key))->change($id, $input)),
            'reply-context' => self::ok($replies->context($id, $input, $this->key)),
            'replies' => self::with($replies->send($id, $input)),
            'replies-lookup' => self::ok($replies->lookup($id, $input)),
            default => (new Reading($this->settings, $tickets, $bot, $input))->answer($name, $id),
        };
    }

    private function health(): array
    {
        $ranges = array_map(static fn ($range) => array(sprintf('U+%04X', $range[0]), sprintf('U+%04X', $range[1])),
            Text::lostRanges());
        return array(
            'contract' => Settings::BRIDGE_CONTRACT,
            'bridge_version' => Settings::bridgeVersion(),
            'osticket_version' => Settings::osticketVersion(),
            'php_version' => PHP_VERSION,
            'server_time' => Time::text(Time::now()),
            'installation_id' => Secret::installationId(),
            'test_mode' => TestMode::isOn(),
            'key' => $this->key,
            'bot_staff_id' => $this->bot?->id(),
            'capabilities' => array(
                'notes' => $this->bot !== null,
                'customer_replies' => $this->bot !== null && $this->settings->repliesOn(),
                'apply_fields' => $this->bot === null ? array() : $this->settings->applyFields(),
                'hold_field' => $this->settings->holdFieldExists(),
                'ticket_number_lookup' => true,
                'ticket_search' => true,
                'history' => true,
                'attachments' => true,
                'max_attachment_bytes' => $this->settings->maxAttachmentBytes(),
                'unstorable_characters' => $ranges,
            ),
            'articles' => Catalog::countArticles(),
            'warnings' => $this->warnings(),
        );
    }

    /** @return string[] */
    private function warnings(): array
    {
        $isForwarded = isset($_SERVER['HTTP_X_FORWARDED_FOR']) || isset($_SERVER['HTTP_X_FORWARDED_PROTO']);
        $isDeclared = Network::contains(Router::proxies(), Network::peer($_SERVER));
        $tables = array(TICKET_TABLE, THREAD_TABLE, THREAD_ENTRY_TABLE, THREAD_EVENT_TABLE, FORM_ANSWER_TABLE);
        return array_keys(array_filter(array(
            'bot_role_can_delete' => $this->bot !== null && $this->bot->canDelete(),
            'allowed_ips_any' => in_array('*', Network::items($this->settings->text('allowed_ips')), true),
            'proxy_not_declared' => $isForwarded && !$isDeclared,
            'tables_without_transactions' => Db::number('SELECT COUNT(*) FROM information_schema.TABLES WHERE'
                . " TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ? AND ENGINE <> 'InnoDB'", array($tables)) > 0,
            'intl_missing' => !Text::canNormalize(),
            'osticket_version_untested' => !Settings::isTestedVersion(),
            'osticket_version_outdated' => Settings::isOutdatedVersion(),
        )));
    }

    public static function ok(array $data): array
    {
        return self::with(array(200, $data));
    }

    private static function with(array $answer): array
    {
        return array($answer[0], array('ok' => true) + $answer[1]);
    }
}
