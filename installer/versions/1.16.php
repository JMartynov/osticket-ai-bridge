<?php
// SPDX-License-Identifier: GPL-2.0-only
// osTicket 1.16: one set of settings for each plugin, and an array for a plugin that is switched off.

return new class extends OsTicketVersion {
    public function tested(): array
    {
        return array('1.16.6');
    }

    public function outdated(): array
    {
        return array('1.16.6');
    }

    public function plugin(string $path): ?Plugin
    {
        PluginManager::clearCache();
        $plugin = PluginManager::allInstalled()[$path] ?? null;
        return (is_array($plugin) ? PluginManager::getInstance($path) : $plugin) ?: null;
    }

    public function save(Plugin $plugin, array $settings, array &$errors): bool
    {
        $plugin->enable();
        return (bool) $plugin->getConfig()->commit($errors);
    }

    public function isOn(Plugin $plugin): bool
    {
        return (bool) $plugin->isActive();
    }

    public function mailServers(): int
    {
        return (int) Email::objects()->filter(array('smtp_active' => 1))->count();
    }

    public function mailSwitch(): string
    {
        return 'Sending Email via SMTP > Status: Disable';
    }

    public function config(Plugin $plugin): PluginConfig
    {
        return $plugin->getConfig();
    }
};
