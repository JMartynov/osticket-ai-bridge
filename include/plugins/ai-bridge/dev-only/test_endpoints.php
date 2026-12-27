<?php
// SPDX-License-Identifier: GPL-2.0-only
// osticket-ai-bridge, test stands only, never in a release (docs/api-contract.md, section 9).
// Creates made-up objects with past dates, plays the customer and other staff, and cleans up.
// The only place that writes to osTicket's tables directly: osTicket has no function for past dates.

namespace AiBridge;

require_once __DIR__ . '/seeder.php';
require_once __DIR__ . '/staff_actions.php';

final class TestEndpoints
{
    public function call(string $method, string $path, callable $read): array
    {
        $routes = array(
            array('GET', '~^/__test__/health\z~', fn () => array('test_mode' => true)),
            array('POST', '~^/__test__/seed\z~', fn () => (new Seeder())->seed($read())),
            array('POST', '~^/__test__/tickets/([1-9]\d{0,9})/customer-message\z~',
                fn ($id) => (new StaffActions())->customerMessage((int) $id, $read())),
            array('POST', '~^/__test__/tickets/([1-9]\d{0,9})/staff-action\z~',
                fn ($id) => (new StaffActions())->act((int) $id, $read())),
            array('GET', '~^/__test__/entries/([1-9]\d{0,9})/stored\z~', fn ($id) => self::stored((int) $id)),
            array('GET', '~^/__test__/runs/([a-z0-9]{8,32})\z~', fn ($run) => (new Run($run))->describe()),
            array('DELETE', '~^/__test__/runs/([a-z0-9]{8,32})\z~', fn ($run) => (new Run($run))->delete()),
        );
        foreach ($routes as list($wanted, $pattern, $handle)) {
            if ($method === $wanted && preg_match($pattern, $path, $found)) {
                return array(200, array('ok' => true) + $handle($found[1] ?? ''));
            }
        }
        throw new ApiError('NOT_FOUND');
    }

    private static function stored(int $id): array
    {
        $row = Db::row('SELECT body, format FROM ' . THREAD_ENTRY_TABLE . ' WHERE id = ?', array($id));
        $entry = $row ? \ThreadEntry::lookup($id) : throw new ApiError('NOT_FOUND');
        return array('entry_id' => $id, 'value' => $row['body'], 'format' => $row['format'],
            'shown_as' => 'html', 'shown_value' => $entry->getBody()->display('html'));
    }
}
