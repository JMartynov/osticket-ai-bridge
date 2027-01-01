<?php
// SPDX-License-Identifier: GPL-2.0-only
// osticket-ai-bridge: articles, canned responses and the lists of departments, statuses and so on.

namespace AiBridge;

final class Catalog
{
    private const MAX_PAGE_BYTES = 900000;
    private const DEPT_ACTIVE = 4;
    private const ACTIVE = 1;
    private const TOPIC_ACTIVE = 2;

    public static function knowledge(int $after, ?int $since, int $limit): array
    {
        $rows = Db::rows('SELECT f.faq_id, f.category_id, f.question, f.answer, f.ispublished, c.ispublic,'
            . ' UNIX_TIMESTAMP(GREATEST(f.updated, c.updated)) AS updated FROM ' . FAQ_TABLE . ' f JOIN ' . FAQ_CATEGORY_TABLE
            . ' c ON c.category_id = f.category_id WHERE f.faq_id > ? AND GREATEST(f.updated, c.updated) >= FROM_UNIXTIME(?)'
            . ' ORDER BY f.faq_id LIMIT ?', array($after, max(86400, (int) $since), $limit + 1));
        $topics = array();
        $ids = array_map(static fn ($row) => (int) $row['faq_id'], $rows);
        foreach (Db::rows('SELECT faq_id, topic_id FROM ' . FAQ_TOPIC_TABLE . ' WHERE faq_id IN ? ORDER BY topic_id',
            array($ids)) as $row) {
            $topics[(int) $row['faq_id']][] = (int) $row['topic_id'];
        }
        $language = self::language();
        return self::page($rows, $limit, 'answer', static fn ($row) => self::long('answer', (string) $row['answer']) + array(
            'faq_id' => (int) $row['faq_id'],
            'category_id' => (int) $row['category_id'],
            'question' => Text::decode((string) $row['question']),
            'visibility' => $row['ispublished'] && $row['ispublic'] ? 'public' : 'internal',
            'language' => $language,
            'topic_ids' => $topics[(int) $row['faq_id']] ?? array(),
            'updated_at' => Time::text((int) $row['updated']),
        ));
    }

    /** @return array{public: int, internal: int} "internal" has the same meaning as in "knowledge" */
    public static function countArticles(): array
    {
        $from = 'SELECT COUNT(*) FROM ' . FAQ_TABLE . ' f JOIN ' . FAQ_CATEGORY_TABLE . ' c ON c.category_id = f.category_id';
        $public = Db::number("$from WHERE f.ispublished <> 0 AND c.ispublic <> 0");
        return array('public' => $public, 'internal' => Db::number($from) - $public);
    }

    public static function templates(Bot $bot, int $after, int $limit): array
    {
        $depts = array_map('intval', $bot->staff->getDepts());
        $rows = Db::rows('SELECT canned_id, dept_id, title, response, lang, UNIX_TIMESTAMP(updated) AS updated FROM '
            . CANNED_TABLE . ' WHERE canned_id > ? AND isenabled = 1 AND dept_id IN ? ORDER BY canned_id LIMIT ?',
            array($after, array(0, ...$depts), $limit + 1));
        return self::page($rows, $limit, 'body', static fn ($row) => self::long('body', (string) $row['response']) + array(
            'template_id' => (int) $row['canned_id'],
            'title' => Text::decode((string) $row['title']),
            'department_id' => Tickets::idOrNull($row['dept_id']),
            'language' => (string) $row['lang'],
            'updated_at' => Time::text((int) $row['updated']),
        ));
    }

    public static function directory(): array
    {
        return array(
            'departments' => self::named('SELECT id, name, pid AS parent FROM ' . DEPT_TABLE . ' WHERE (flags & ?) > 0 ORDER BY id',
                array(self::DEPT_ACTIVE), array('parent_id' => 'parent')),
            'teams' => self::named('SELECT team_id AS id, name FROM ' . TEAM_TABLE . ' WHERE (flags & ?) > 0 ORDER BY team_id',
                array(self::ACTIVE)),
            'topics' => self::named('SELECT topic_id AS id, topic AS name, topic_pid AS parent FROM ' . TOPIC_TABLE
                . ' WHERE (flags & ?) > 0 ORDER BY topic_id', array(self::TOPIC_ACTIVE), array('parent_id' => 'parent')),
            'statuses' => array_map(static fn ($row) => array('id' => (int) $row['id'],
                'name' => Text::decode($row['name']), 'state' => $row['state']),
                Db::rows('SELECT id, name, state FROM ' . TICKET_STATUS_TABLE . ' WHERE state IN ? AND (mode & ?) > 0 ORDER BY id',
                    array(array('open', 'closed', 'archived'), self::ACTIVE))),
            'priorities' => self::named('SELECT priority_id AS id, priority AS name FROM ' . TICKET_PRIORITY_TABLE
                . ' ORDER BY priority_id', array()),
            'sla_plans' => array_map(static fn ($row) => array('id' => (int) $row['id'],
                'name' => Text::decode($row['name']), 'grace_hours' => (int) $row['grace_period']),
                Db::rows('SELECT id, name, grace_period FROM ' . SLA_TABLE . ' WHERE (flags & ?) > 0 ORDER BY id',
                    array(self::ACTIVE))),
            'staff_access' => self::staffAccess(),
        );
    }

    /** Which departments each active person belongs to; the main one and the additional ones. */
    private static function staffAccess(): array
    {
        $access = array();
        foreach (Db::rows('SELECT s.staff_id, s.dept_id, s.assigned_only, a.dept_id AS extra FROM ' . STAFF_TABLE
            . ' s LEFT JOIN ' . STAFF_DEPT_TABLE . ' a ON a.staff_id = s.staff_id WHERE s.isactive = 1'
            . ' ORDER BY s.staff_id, a.dept_id') as $row) {
            $id = (int) $row['staff_id'];
            $access[$id] ??= array('staff_id' => $id, 'department_ids' => array((int) $row['dept_id']),
                'assigned_only' => (bool) $row['assigned_only']);
            if ((int) $row['extra'] > 0 && !in_array((int) $row['extra'], $access[$id]['department_ids'], true)) {
                $access[$id]['department_ids'][] = (int) $row['extra'];
            }
        }
        return array_values($access);
    }

    private static function named(string $select, array $values, array $parents = array()): array
    {
        return array_map(static function ($row) use ($parents) {
            $one = array('id' => (int) $row['id'], 'name' => Text::decode((string) $row['name']));
            foreach ($parents as $field => $column) {
                $one[$field] = Tickets::idOrNull($row[$column]);
            }
            return $one;
        }, Db::rows($select, $values));
    }

    /** @return array<string, string|bool> the text, and whether its end is missing */
    private static function long(string $name, string $stored): array
    {
        list($text, $isCut) = Text::fromColumn($stored, Text::fromHtml($stored));
        return array($name => $text, "{$name}_truncated" => $isCut);
    }

    /** At most $limit items and about 1 MB; at least one item, so that the client always advances. */
    private static function page(array $rows, int $limit, string $long, callable $describe): array
    {
        $items = array();
        $bytes = 0;
        foreach (array_slice($rows, 0, $limit) as $row) {
            $item = $describe($row);
            $bytes += strlen($item[$long]);
            if ($items && $bytes > self::MAX_PAGE_BYTES) {
                break;
            }
            $items[] = $item;
        }
        return array('items' => $items, 'has_more' => count($rows) > count($items));
    }

    private static function language(): string
    {
        global $cfg;
        return (string) ($cfg && $cfg->getPrimaryLanguage() ? $cfg->getPrimaryLanguage() : 'en_US');
    }
}
