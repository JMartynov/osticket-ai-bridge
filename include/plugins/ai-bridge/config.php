<?php
// SPDX-License-Identifier: GPL-2.0-only
// osticket-ai-bridge: the settings page (docs/api-contract.md, section 3).

require_once INCLUDE_DIR . 'class.plugin.php';
require_once INCLUDE_DIR . 'class.forms.php';
require_once __DIR__ . '/lib/keys.php';
require_once __DIR__ . '/lib/network.php';

class AiBridgeConfig extends PluginConfig
{
    public const KEYS = array('reading_key', 'reading_key_next', 'action_key', 'action_key_next');
    public const APPLY = array('status', 'priority', 'department', 'staff', 'team');

    public function getOptions()
    {
        $options = $this->page();
        foreach ($options as $name => $field) {
            // Without an id of its own, ticking one box would tick all of them.
            $field->set('id', $name);
        }
        return $options;
    }

    private function page(): array
    {
        $key = 'Make one outside osTicket, for example with "openssl rand -hex 32", and paste it here. '
            . 'Only its hash is stored and shown afterwards. Empty: the key does not exist.';
        return array(
            'head_access' => $this->head('Access', 'Without a bot account, a key and an address, nothing works.'),
            'bot_staff_id' => $this->text('Bot account', 'User name or number of the staff account that '
                . 'the bridge works as. Give it only the departments and permissions it needs, never "delete".', 32),
            'reading_key' => $this->text('Reading key', $key, 128),
            'reading_key_next' => $this->text('Reading key, successor', 'Works together with the first '
                . 'one while you change keys. Then move it up and empty this field.', 128),
            'allowed_ips' => $this->text('Allowed addresses', 'Addresses or networks (CIDR), separated by '
                . 'commas. Empty: nobody. Behind a reverse proxy set TRUSTED_PROXIES in ost-config.php first.', 1000),
            'require_https' => $this->tick('Refuse plain HTTP', '', true),
            'head_read' => $this->head('Reading', 'Names of fields, separated by commas, as in Admin Panel > Forms.'),
            'custom_fields' => $this->text('Readable fields', 'Ticket, customer and organisation fields. '
                . 'Empty: none.', 1000),
            'vip_field' => $this->text('VIP field', 'Customer or organisation field that marks a VIP.', 64),
            'hold_field' => $this->text('Hold field', 'Ticket field for a legal or billing hold. '
                . 'Customer replies need it.', 64),
            'max_attachment_mb' => $this->text('Largest attachment in MB', '1 to 100.', 3, '25'),
            'head_act' => $this->head('Approved actions', 'Off after installation. Each needs the action key '
                . 'and an approval by a person in the framework.'),
            'action_key' => $this->text('Action key', $key, 128),
            'action_key_next' => $this->text('Action key, successor', '', 128),
            'customer_replies' => $this->tick('Customer replies', 'Allow sending approved replies'),
            'apply_status' => $this->tick('Change status', 'Allow approved changes: open and closed only'),
            'apply_priority' => $this->tick('Change priority', 'Allow approved changes'),
            'apply_department' => $this->tick('Change department', 'Allow approved transfers'),
            'apply_staff' => $this->tick('Assign to a person', 'Allow approved assignments'),
            'apply_team' => $this->tick('Assign to a team', 'Allow approved assignments'),
        );
    }

    /** Checks the page and replaces new keys by their hashes before anything is stored. */
    public function pre_save(&$config, &$errors)
    {
        foreach (self::KEYS as $name) {
            $config[$name] = $this->hashed($name, trim((string) $config[$name]), $errors);
        }
        $set = array_filter(array_intersect_key($config, array_flip(self::KEYS)));
        if (count(array_unique($set)) !== count($set)) {
            $errors['err'] = 'All keys must be different.';
        }
        $config['bot_staff_id'] = $this->botId(trim((string) $config['bot_staff_id']), $errors);
        $this->checkAddresses((string) $config['allowed_ips'], $errors);
        $this->checkSize((string) $config['max_attachment_mb'], $errors);
        return !$errors;
    }

    private function checkAddresses(string $entered, array &$errors): void
    {
        foreach (array_diff(AiBridge\Network::items($entered), array('*')) as $item) {
            if (!AiBridge\Network::isValid($item)) {
                $this->refuse($errors, 'allowed_ips', 'Allowed addresses: this is no address or network.');
            }
        }
    }

    private function checkSize(string $entered, array &$errors): void
    {
        $size = preg_match('/^\d{1,3}\z/', $entered) ? (int) $entered : 0;
        if (!in_array($size, range(1, 100), true)) {
            $this->refuse($errors, 'max_attachment_mb', 'Largest attachment: enter a number from 1 to 100.');
        }
    }

    private function hashed(string $name, string $entered, array &$errors): string
    {
        if ($entered === '' || $entered === (string) $this->get($name)) {
            return $entered;
        }
        if (!AiBridge\Keys::isStrong($entered)) {
            $this->refuse($errors, $name, 'A key needs 43 to 128 characters of A-Z a-z 0-9 _ - '
                . 'and must be random.');
            return '';
        }
        return AiBridge\Keys::hash($entered);
    }

    private function botId(string $entered, array &$errors): string
    {
        if ($entered === '') {
            return '';
        }
        $staff = Staff::lookup(ctype_digit($entered) ? (int) $entered : array('username' => $entered));
        if (!$staff || !$staff->isActive()) {
            $this->refuse($errors, 'bot_staff_id', 'Bot account: no active staff account with this name or number.');
            return '';
        }
        return (string) $staff->getId();
    }

    /** 1.16.6 shows errors of the form fields only, later versions also the general one. */
    private function refuse(array &$errors, string $field, string $message): void
    {
        $errors['err'] = $message;
        if ($this->form && ($shown = $this->form->getField($field))) {
            $shown->addError($message);
        }
    }

    private function text(string $label, string $hint, int $length, string $default = '')
    {
        return new TextboxField(array('label' => $label, 'hint' => $hint, 'required' => false, 'default' => $default,
            'configuration' => array('size' => 60, 'length' => $length)));
    }

    private function tick(string $label, string $text, bool $default = false)
    {
        return new BooleanField(array('label' => $label, 'required' => false, 'default' => $default,
            'configuration' => array('desc' => $text)));
    }

    private function head(string $label, string $hint)
    {
        return new SectionBreakField(array('label' => $label, 'hint' => $hint));
    }
}
