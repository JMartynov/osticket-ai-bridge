<?php
// SPDX-License-Identifier: GPL-2.0-only
// osticket-ai-bridge, test stands only, never in a release: installs and sets up the plugin.
// Usage in the container: php stand_setup.php '{"settings": {...}}'   Prints JSON.

if (PHP_SAPI !== 'cli' || getenv('OSTICKET_TEST_MODE') !== '1') {
    http_response_code(404);
    exit(1);
}
error_reporting(E_ALL & ~E_WARNING & ~E_NOTICE & ~E_DEPRECATED);
chdir(dirname(__DIR__, 4));
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['REQUEST_METHOD'] = 'GET';
require 'main.inc.php';
foreach (array('ticket', 'staff', 'plugin', 'forms', 'dynamic_forms') as $class) {
    require_once INCLUDE_DIR . "class.$class.php";
}

final class StandSetup
{
    private const PLUGIN = 'plugins/ai-bridge';
    private const PERMISSIONS = array('ticket.create', 'ticket.edit', 'ticket.assign', 'ticket.transfer', 'ticket.reply',
        'ticket.close');

    public function run(array $input): array
    {
        $bot = $this->bot();
        $ids = array(
            'bot' => $bot,
            'agent' => $this->staff('standagent', 1, $this->role('Stand agent', array('ticket.merge', 'ticket.link', ...self::PERMISSIONS))),
            'hidden_department' => $this->department('Hidden from the bot'),
            'open_department' => $this->department('Second level'),
        );
        $this->sql('INSERT IGNORE INTO ' . STAFF_DEPT_TABLE . " SET staff_id=$bot, dept_id=" . $ids['open_department']
            . ', role_id=' . $this->role('Stand bot', self::PERMISSIONS) . ', flags=1');
        foreach (array(array('T', 'on_hold', 'bool'), array('T', 'product_version', 'text'),
            array('T', 'internal_remark', 'text'), array('T', '', 'text'),
            array('T', 'upload', 'files'),
            array('U', 'vip', 'bool'), array('U', 'region', 'text')) as $field) {
            $this->field(...$field);
        }
        return $ids + array('settings' => $this->configure($input['settings'] + array('bot_staff_id' => 'standbot')));
    }

    private function configure(array $settings): array
    {
        $errors = array();
        $manager = new PluginManager();
        $row = $this->one('SELECT id FROM ' . PLUGIN_TABLE . " WHERE install_path='" . self::PLUGIN . "'");
        if (!$row) {
            $manager->install(self::PLUGIN);
            $row = $this->one('SELECT id FROM ' . PLUGIN_TABLE . " WHERE install_path='" . self::PLUGIN . "'");
        }
        // As the settings page sends it: a box that is not ticked is not sent at all.
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $ticks = array_keys(array_filter($settings, static fn ($value) => $value === true));
        $_POST = $settings = array_filter($settings, 'is_string') + array('name' => 'Stand', 'isactive' => '1', 'notes' => '')
            + ($ticks ? array('_field-checkboxes' => $ticks) : array());
        if (str_starts_with(THIS_VERSION, 'v1.16')) {
            $plugin = Plugin::lookup($row['id']);
            $plugin->enable();
            $saved = $plugin->getConfig()->commit($errors);
        } else {
            $this->sql('UPDATE ' . PLUGIN_TABLE . ' SET isactive=1 WHERE id=' . (int) $row['id']);
            $plugin = PluginManager::lookup((int) $row['id']);
            $old = $this->one('SELECT id FROM ' . PLUGIN_INSTANCE_TABLE . ' WHERE plugin_id=' . (int) $row['id']);
            $saved = $old ? $plugin->getInstance((int) $old['id'])->update($settings, $errors)
                : $plugin->addInstance($settings, $errors);
        }
        $stored = array();
        $result = db_query('SELECT `key`, value FROM ' . CONFIG_TABLE . " WHERE namespace LIKE 'plugin.%'");
        while ($one = db_fetch_array($result)) {
            $stored[$one['key']] = $one['value'];
        }
        return array('saved' => (bool) $saved && !$errors, 'errors' => $errors, 'stored' => $stored);
    }

    private function bot(): int
    {
        return $this->staff('standbot', 1, $this->role('Stand bot', self::PERMISSIONS));
    }

    private function role(string $name, array $permissions): int
    {
        $json = json_encode(array_fill_keys($permissions, 1));
        $id = $this->ensure(ROLE_TABLE, 'id', 'name', $name, "flags=1, notes='', permissions=" . db_input($json));
        $this->sql('UPDATE ' . ROLE_TABLE . ' SET permissions=' . db_input($json) . " WHERE id=$id");
        return $id;
    }

    private function staff(string $username, int $dept, int $role): int
    {
        return $this->ensure(STAFF_TABLE, 'staff_id', 'username', $username, "dept_id=$dept, role_id=$role, isactive=1,"
            . " firstname='Test', lastname=" . db_input(ucfirst($username)) . ", signature='', permissions='[]', email="
            . db_input("$username@example.test"));
    }

    private function department(string $name): int
    {
        $id = $this->ensure(DEPT_TABLE, 'id', 'name', $name, "flags=4, signature='', ispublic=0");
        $this->sql('UPDATE ' . DEPT_TABLE . " SET path='/$id/' WHERE id=$id");
        return $id;
    }

    private function field(string $form, string $name, string $type): void
    {
        $id = $this->one('SELECT id FROM ' . FORM_SEC_TABLE . " WHERE type='$form' ORDER BY id LIMIT 1")['id'];
        $flags = DynamicFormField::FLAG_ENABLED | DynamicFormField::FLAG_CLIENT_VIEW | DynamicFormField::FLAG_CLIENT_EDIT
            | DynamicFormField::FLAG_AGENT_VIEW | DynamicFormField::FLAG_AGENT_EDIT;
        $label = $name ?: 'Field without a name';
        $this->ensure(FORM_FIELD_TABLE, 'id', 'label', $label, "form_id=$id, type='$type', name='$name', sort=20, flags=$flags");
    }

    private function ensure(string $table, string $key, string $column, string $value, string $rest): int
    {
        $find = "SELECT `$key` AS id FROM $table WHERE `$column`=" . db_input($value);
        if (!$this->one($find)) {
            $this->sql("INSERT INTO $table SET `$column`=" . db_input($value) . ", created=NOW(), updated=NOW(), $rest");
        }
        return (int) $this->one($find)['id'];
    }

    private function sql(string $sql): void
    {
        if (!db_query($sql)) {
            throw new RuntimeException(db_error());
        }
    }

    private function one(string $sql): ?array
    {
        return db_fetch_array(db_query($sql)) ?: null;
    }
}

echo json_encode((new StandSetup())->run(json_decode($argv[1] ?? '{}', true) + array('settings' => array()))), "\n";
