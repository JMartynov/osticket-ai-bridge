<?php
// SPDX-License-Identifier: GPL-2.0-only
// osticket-ai-bridge: the stored settings as typed values.

namespace AiBridge;

final class Settings
{
    public const BRIDGE_CONTRACT = '1.2';
    private const TESTED = array('1.18.5', '1.17.9', '1.18.1', '1.16.6');
    private const OUTDATED = array('1.18.1', '1.16.6');

    public function __construct(private readonly \AiBridgeConfig $config)
    {
    }

    public function text(string $name): string
    {
        return trim((string) $this->config->get($name));
    }

    public function isOn(string $name): bool
    {
        return (bool) $this->config->get($name);
    }

    /** @return array<string, string[]> */
    public function keys(): array
    {
        return array(
            Keys::READING => array($this->text('reading_key'), $this->text('reading_key_next')),
            Keys::ACTION => array($this->text('action_key'), $this->text('action_key_next')),
        );
    }

    /** @return string[] */
    public function customFields(): array
    {
        return Network::items($this->text('custom_fields'));
    }

    public function maxAttachmentBytes(): int
    {
        return min(100, max(1, (int) $this->text('max_attachment_mb') ?: 25)) * 1048576;
    }

    /** @return string[] fields that an approved change may touch */
    public function applyFields(): array
    {
        if (!self::isTestedVersion()) {
            return array();
        }
        return array_values(array_filter(\AiBridgeConfig::APPLY, fn ($name) => $this->isOn("apply_$name")));
    }

    /** Replies also need the hold field; without it nobody could stop them for a ticket. */
    public function repliesOn(): bool
    {
        return $this->isOn('customer_replies') && self::isTestedVersion() && $this->holdFieldExists();
    }

    public function holdFieldExists(): bool
    {
        $name = $this->text('hold_field');
        return $name !== '' && Db::number('SELECT COUNT(*) FROM ' . FORM_FIELD_TABLE . ' f JOIN ' . FORM_SEC_TABLE
            . " s ON s.id = f.form_id WHERE f.name = ? AND s.type IN ('T', 'G')", array($name)) > 0;
    }

    public static function osticketVersion(): string
    {
        return ltrim((string) THIS_VERSION, 'v');
    }

    public static function isTestedVersion(): bool
    {
        return in_array(self::osticketVersion(), self::TESTED, true);
    }

    public static function isOutdatedVersion(): bool
    {
        return in_array(self::osticketVersion(), self::OUTDATED, true);
    }

    public static function bridgeVersion(): string
    {
        return (string) (include dirname(__DIR__) . '/plugin.php')['version'];
    }
}
