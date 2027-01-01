<?php
// SPDX-License-Identifier: GPL-2.0-only
// What differs between the versions of osTicket. One file for each series: to support a new series, add
// a file such as "1.19.php" that returns its object. The rest of the setup stays as it is.

abstract class OsTicketVersion
{
    /** @return string[] complete versions that were tested with the plugin */
    abstract public function tested(): array;

    /** @return string[] tested versions that no longer get security fixes */
    public function outdated(): array
    {
        return array();
    }

    /** @return array{0: string, 1: string} lowest PHP version, and the first one that was not tested */
    public function php(): array
    {
        return array('8.1', '8.5');
    }

    /** @return string[] modules that PHP must have, next to those of osTicket itself */
    public function modules(): array
    {
        return array('json', 'mbstring');
    }

    /** @return array<string, string> useful modules, and what is worse without them */
    public function usefulModules(): array
    {
        return array('intl' => 'some languages are searched less well');
    }

    /** The plugin's entry in osTicket; it may not be switched on yet. */
    abstract public function plugin(string $path): ?Plugin;

    /** Switches the plugin on and saves its settings. $errors gets osTicket's reasons for a refusal. */
    abstract public function save(Plugin $plugin, array $settings, array &$errors): bool;

    /** The place where osTicket keeps the plugin's settings. */
    abstract public function config(Plugin $plugin): PluginConfig;

    /** How many mail servers (SMTP) are switched on for sending. */
    abstract public function mailServers(): int;

    /** Where an administrator switches one off, on the page of its address. */
    abstract public function mailSwitch(): string;

    /** Switched on, with exactly one set of settings: with none or two the plugin answers nobody. */
    abstract public function isOn(Plugin $plugin): bool;

    /** The series "1.18" for version "1.18.5"; null: nobody has looked at this series yet. */
    public static function of(string $version): ?self
    {
        $series = implode('.', array_slice(explode('.', $version), 0, 2));
        return in_array($series, self::series(), true) ? require __DIR__ . "/$series.php" : null;
    }

    /** To take something back from an osTicket that was updated to a series that nobody has looked at. */
    public static function newest(): self
    {
        $series = self::series();
        return require __DIR__ . '/' . end($series) . '.php';
    }

    /** @return string[] */
    public static function series(): array
    {
        $files = glob(__DIR__ . '/[0-9]*.php') ?: array();
        $names = array_map(static fn(string $file): string => basename($file, '.php'), $files);
        natsort($names);
        return array_values($names);
    }
}

/** Since 1.17, a plugin has "instances", each with its own settings. The setup uses exactly one. */
abstract class OsTicketWithInstances extends OsTicketVersion
{
    public function plugin(string $path): ?Plugin
    {
        PluginManager::clearCache();
        return PluginManager::allInstalled()[$path] ?? null;
    }

    public function save(Plugin $plugin, array $settings, array &$errors): bool
    {
        $plugin->update(array('isactive' => 1, 'notes' => ''), $errors);
        $instance = $this->instance($plugin);
        return (bool) ($instance ? $instance->update($settings, $errors) : $plugin->addInstance($settings, $errors));
    }

    public function config(Plugin $plugin): PluginConfig
    {
        $instance = $this->instance($plugin) ?? throw new SetupError('The plugin has no instance any more',
            'Run: remove. After that: install');
        return $instance->getConfig();
    }

    public function isOn(Plugin $plugin): bool
    {
        $on = 0;
        foreach (PluginInstance::objects()->filter(array('plugin_id' => $plugin->getId())) as $instance) {
            $on += $instance->isEnabled() ? 1 : 0;
        }
        return $plugin->isActive() && $on === 1;
    }

    public function mailServers(): int
    {
        return (int) SmtpAccount::objects()->filter(array('active' => 1))->count();
    }

    public function mailSwitch(): string
    {
        return 'Outgoing (SMTP) > Status: Disable';
    }

    private function instance(Plugin $plugin): ?PluginInstance
    {
        // Asked anew: the list that the plugin object holds does not know an instance made just now.
        return PluginInstance::objects()->filter(array('plugin_id' => $plugin->getId()))->first() ?: null;
    }
}
