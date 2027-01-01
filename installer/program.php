<?php
// SPDX-License-Identifier: GPL-2.0-only
// osticket-ai-bridge: installs the plugin on an osTicket server and removes it again. Command line only.
// It uses osTicket's own functions, writes no SQL and changes no file of osTicket.

const USAGE = <<<'TEXT'
Usage: php setup.php COMMAND [options]

  check      look at the server and change nothing
  install    install the plugin, a bot account and a reading key, then print a connection code
  new-code   replace the reading key; the old connection code stops working
  allow      add an address that may connect: --allow ADDRESS
  remove     take away everything that "install" made; notes in tickets stay

  --web-root FOLDER    folder of osTicket, if it is not in a usual place such as /var/www/html
  --allow ADDRESS      address or network (CIDR) of the computer with Claude; several with commas
  --department NAME    department whose tickets the bot may see; repeat it for more.
                       Without it: only osTicket's default department
  --email ADDRESS      address of the bot account; osTicket wants one, nothing is sent to it
  --plain-http         accept connections without HTTPS. Only for a test on one computer
  --yes                do not ask before changing something

TEXT;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

/** Why it stopped and what to do next: no error without a next step. */
final class SetupError extends RuntimeException
{
    public function __construct(string $what, public readonly string $next)
    {
        parent::__construct($what);
    }
}

/** What was examined. Everything is looked at before the first change, and shown as one list. */
final class Findings
{
    private int $problems = 0;

    public function ok(string $what): void
    {
        $this->line('ok', $what);
    }

    public function warning(string $what, string $next): void
    {
        $this->line('!', $what, $next);
    }

    public function problem(string $what, string $next): void
    {
        $this->problems++;
        $this->line('X', $what, $next);
    }

    /** Stops the script if something is in the way. */
    public function settle(string $next): void
    {
        if ($this->problems) {
            $count = $this->problems === 1 ? '1 problem' : "$this->problems problems";
            throw new SetupError("$count found; nothing was changed", $next);
        }
    }

    private function line(string $sign, string $what, string $next = ''): void
    {
        echo '  ' . str_pad($sign, 4) . "$what\n" . ($next === '' ? '' : "      -> $next\n");
    }
}

/** setup.log next to this script: steps and kinds of errors. Never a key, an address or a name. */
final class Record
{
    public static function add(string $what): void
    {
        // A folder that cannot be written is no reason to stop.
        @file_put_contents(__DIR__ . '/setup.log', gmdate('Y-m-d\TH:i:s\Z') . " $what\n", FILE_APPEND);
    }
}

/** What was typed after "php setup.php". */
final class Options
{
    private const WITH_VALUE = array('web-root', 'allow', 'department', 'email');
    private const SWITCHES = array('plain-http', 'yes');

    /** @var array<string, string[]> */
    private array $given = array();

    public function __construct(array $words)
    {
        while ($words) {
            $word = (string) array_shift($words);
            $name = str_starts_with($word, '--') ? substr($word, 2) : '';
            if (in_array($name, self::SWITCHES, true)) {
                $this->given[$name] = array('1');
            } elseif (in_array($name, self::WITH_VALUE, true) && $words) {
                $this->given[$name][] = trim((string) array_shift($words));
            } else {
                throw new SetupError("not understood: $word", 'See all commands and options with: php setup.php help');
            }
        }
    }

    public function has(string $name): bool
    {
        return isset($this->given[$name]);
    }

    public function one(string $name): string
    {
        return $this->given[$name][0] ?? '';
    }

    /** @return string[] */
    public function all(string $name): array
    {
        return $this->given[$name] ?? array();
    }
}

/** The files: osTicket's folder, the plugin's folder and the note about what this script made. */
final class Place
{
    public readonly string $root;
    public readonly string $plugin;
    private readonly string $source;
    private readonly string $record;

    public function __construct(string $root)
    {
        $usual = self::usual();
        if ($root === '' && count($usual) === 1) {
            $root = $usual[0];
        }
        $found = $root === '' ? false : realpath($root);
        if ($found === false || !is_file("$found/main.inc.php") || !is_file("$found/include/ost-config.php")) {
            throw new SetupError($root === '' ? 'the folder of osTicket is not clear'
                : 'this is not the folder of an installed osTicket', $usual ? 'Choose one: ' . implode(' or ',
                array_map(static fn(string $folder): string => "--web-root $folder", $usual))
                : 'Add --web-root with the folder that has main.inc.php and include/ost-config.php in it.');
        }
        $this->root = $found;
        $this->plugin = "$found/include/plugins/ai-bridge";
        $this->source = __DIR__ . '/ai-bridge';
        // osTicket's .htaccess refuses every request to "include"; the file holds no secret anyway.
        $this->record = "$found/include/plugins/ai-bridge/.setup.json";
    }

    /** @return string[] the usual places where osTicket was found, so that nobody has to search */
    private static function usual(): array
    {
        $usual = array('/var/www/html', '/var/www/osticket', '/var/www/html/osticket', '/var/www/osticket/upload',
            '/usr/share/nginx/html', '/usr/share/nginx/osticket', '/srv/osticket', '/srv/www/osticket');
        $found = array_filter($usual, static fn(string $folder): bool => is_file("$folder/include/ost-config.php"));
        return array_values($found);
    }

    public function examine(Findings $findings): void
    {
        is_file("$this->source/plugin.php")
            ? $findings->ok('The files of the plugin are there')
            : $findings->problem('The folder "ai-bridge" is missing next to setup.php',
                'Copy the whole folder "server" of the package to this server again.');
        if (is_link($this->plugin) || (file_exists($this->plugin) && !is_file($this->record))) {
            $findings->problem("$this->plugin exists already and was not made by this script",
                'Remove the plugin in Admin Panel > Manage > Plugins, then move this folder away.');
        }
        $folder = is_dir($this->plugin) ? $this->plugin : dirname($this->plugin);
        is_writable($folder)
            ? $findings->ok("The folder for plugins can be written")
            : $findings->problem("This account may not write to $folder", 'Run the same command with sudo.');
        $free = (int) (disk_free_space(dirname($this->plugin)) / 1048576);
        $free >= 20 || $findings->problem("Only $free MB are free", 'Make at least 20 MB free on this disk.');
    }

    public function isReady(): bool
    {
        $folder = is_dir($this->plugin) ? $this->plugin : dirname($this->plugin);
        return is_file("$this->source/plugin.php") && is_writable($folder)
            && (!file_exists($this->plugin) || $this->isOurs());
    }

    /** Every file is there, whole, and readable for the web server. */
    public function isComplete(): bool
    {
        foreach ($this->files() as $name => $path) {
            $target = "$this->plugin/$name";
            if (!is_file($target) || hash_file('sha256', $path) !== hash_file('sha256', $target)
                || (fileperms($target) & 0044) !== 0044) {
                return false;
            }
        }
        return true;
    }

    /** @return array<string, string> name in the plugin => file of the release */
    private function files(): array
    {
        $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->source,
            FilesystemIterator::SKIP_DOTS));
        $files = array();
        foreach ($items as $item) {
            $name = str_replace('\\', '/', substr($item->getPathname(), strlen($this->source) + 1));
            str_starts_with($name, 'dev-only') || $files[$name] = $item->getPathname();
        }
        return $files;
    }

    public function copy(): void
    {
        is_dir($this->plugin) && $this->refuseLinks();
        $this->remember($this->made());
        foreach ($this->files() as $name => $path) {
            $target = "$this->plugin/$name";
            $folder = dirname($target);
            if ((!is_dir($folder) && !mkdir($folder, 0755, true)) || !copy($path, $target)) {
                throw new SetupError("could not write $target", 'Check the rights and the free space, then run this again.');
            }
            chmod($folder, 0755);
            chmod($target, 0644);
        }
    }

    /** This runs as administrator: a link in the folder could lead the copy to any file of the server. */
    private function refuseLinks(): void
    {
        $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->plugin,
            FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
        foreach ($items as $item) {
            self::refuseLink($item->getPathname());
        }
    }

    private static function refuseLink(string $path): void
    {
        if (is_link($path)) {
            throw new SetupError("there is a link in the folder of the plugin: $path",
                'This script makes no links. Find out who made it, delete it, then run this again.');
        }
    }

    /** @return array<string, int> numbers of the things this script made */
    public function made(): array
    {
        $made = is_file($this->record) ? json_decode((string) file_get_contents($this->record), true) : array();
        if (!is_array($made)) {
            throw new SetupError("$this->record cannot be read",
                'Remove the plugin in Admin Panel > Manage > Plugins, delete its folder, then install again.');
        }
        return array_map('intval', $made);
    }

    public function remember(array $made): void
    {
        self::refuseLink($this->plugin);
        self::refuseLink($this->record);
        if (!is_dir($this->plugin) && !mkdir($this->plugin, 0755)) {
            throw new SetupError("could not make $this->plugin",
                'Check the rights of this folder, then run the same command again.');
        }
        if (file_put_contents($this->record, json_encode($made, JSON_FORCE_OBJECT) . "\n") === false) {
            throw new SetupError("could not write $this->record",
                'Check the rights of this folder, then run the same command again.');
        }
        chmod($this->record, 0644);
    }

    public function isOurs(): bool
    {
        return is_file($this->record);
    }

    /** The note about what was made goes last, so that a stopped removal can be repeated. */
    public function delete(): void
    {
        $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->plugin,
            FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            $path = $item->getPathname();
            if ($path === $this->record) {
                continue;
            }
            if (!($item->isDir() && !$item->isLink() ? rmdir($path) : unlink($path))) {
                throw new SetupError("could not delete $path",
                'Check the rights of this folder, then run the same command again.');
            }
        }
        if (!unlink($this->record) || !rmdir($this->plugin)) {
            throw new SetupError("could not delete $this->plugin",
                'Check the rights of this folder, then run the same command again.');
        }
    }
}

/** osTicket's side. Every change goes through osTicket's own classes. */
final class Helpdesk
{
    private const PLUGIN = 'plugins/ai-bridge';
    private const NAME = 'Support agent (AI)';
    private const USER = 'support-agent';

    private readonly ?OsTicketVersion $rules;

    public function __construct()
    {
        $this->rules = OsTicketVersion::of($this->version());
    }

    /** Everything that osTicket must fulfil before the first change. */
    public function examine(Findings $findings, bool $new): void
    {
        $version = $this->version();
        if ($this->rules === null) {
            $findings->problem("osTicket $version is not supported",
                'Supported are the series ' . implode(', ', OsTicketVersion::series())
                . '. Update osTicket, or use a copy with such a version.');
            return;
        }
        if (in_array($version, $this->rules->outdated(), true)) {
            $findings->warning("osTicket $version works, but gets no security fixes any more",
                'Plan an update of osTicket.');
        } elseif (in_array($version, $this->rules->tested(), true)) {
            $findings->ok("osTicket $version");
        } else {
            $findings->warning("osTicket $version was not tested; " . implode(' and ', $this->rules->tested())
                . ' of the same series was', 'Try it on a copy of your osTicket first.');
        }
        list($lowest, $untested) = $this->rules->php();
        if (version_compare(PHP_VERSION, $lowest, '<')) {
            $findings->problem('PHP ' . PHP_VERSION . " is too old",
                "Use PHP $lowest or later, for this command and for the web server.");
        } elseif (version_compare(PHP_VERSION, $untested, '>=')) {
            $findings->warning('PHP ' . PHP_VERSION . ' was not tested', 'Try it on a copy of your osTicket first.');
        } else {
            $findings->ok('PHP ' . PHP_VERSION);
        }
        foreach ($this->rules->usefulModules() as $module => $loss) {
            extension_loaded($module) || $findings->warning("The PHP module \"$module\" is missing: $loss",
                "Install it for the web server, for example: apt-get install php-$module");
        }
        foreach ($this->rules->modules() as $module) {
            extension_loaded($module) || $findings->problem("PHP lacks the module \"$module\"",
                "Install it, for example: apt-get install php-$module");
        }
        if (!$new) {
            return;
        }
        if ($this->isPluginKnown()) {
            $findings->problem('osTicket already has a plugin "ai-bridge" that this script did not install',
                'Remove it in Admin Panel > Manage > Plugins.');
        }
        if (Staff::lookup(array('username' => self::USER))) {
            $findings->problem('An agent "' . self::USER . '" exists already',
                'Rename or delete it in Admin Panel > Agents. The setup makes its own.');
        }
        if (Role::lookup(array('name' => self::NAME))) {
            $findings->problem('A role "' . self::NAME . '" exists already',
                'Rename or delete it in Admin Panel > Agents > Roles.');
        }
    }

    /** Claude works without articles too, but then nobody knows why it finds nothing. */
    public function examineArticles(Findings $findings): void
    {
        $all = (int) FAQ::objects()->count();
        $public = (int) FAQ::objects()->filter(array('ispublished__gt' => 0, 'category__ispublic__gt' => 0))->count();
        if ($all === 0) {
            $findings->warning('The FAQ of osTicket is empty, so Claude finds no article',
                'Add articles in the Agent Panel > Knowledgebase > FAQs. The setup works without them too.');
        } elseif ($public === 0) {
            $findings->warning("No FAQ article is public ($all internal). Claude finds them, but takes no text for"
                . ' customers from them', 'Make the article and its category public in the Agent Panel > Knowledgebase,'
                . ' if customers may read it.');
        } else {
            $findings->ok("FAQ articles: $public public, " . ($all - $public) . ' internal');
        }
    }

    /** A copy of a real osTicket keeps its mail settings, and whoever tries something there writes to real customers. */
    public function examineMail(Findings $findings): void
    {
        if ($this->rules === null) {
            return; // not supported, and nobody knows where this series keeps its mail servers
        }
        $servers = $this->rules->mailServers();
        $servers > 0 && $findings->warning("This osTicket can send e-mail over $servers mail server(s) (SMTP)",
            "In a test copy, switch each one off: Admin Panel > Emails > Emails > the address > {$this->rules->mailSwitch()}.");
        // Without a mail server, or if it fails, osTicket uses PHP's own mail function.
        $program = trim(explode(' ', trim((string) ini_get('sendmail_path')))[0], '"\'');
        $canSend = function_exists('mail') && $program !== '' && !in_array(basename($program), array('true', 'false'), true)
            && (!str_starts_with($program, '/') || is_executable($program));
        $canSend && $findings->warning("This osTicket can send e-mail with the program $program of this server",
            'In a test copy, set sendmail_path = /bin/true in the php.ini of the web server and in '
            . (php_ini_loaded_file() ?: 'the php.ini of this command')
            . ', then restart PHP-FPM (with Nginx) or Apache. Files in conf.d and those of a PHP-FPM pool win over php.ini.');
        // The web server can have other settings, so this does not say that nothing can be sent.
        $servers > 0 || $canSend || $findings->ok('No way to send e-mail was found with the PHP settings of this command.'
            . ' The website can have others: test it once with your own address');
    }

    /** What people switch off or delete by mistake after the installation. */
    public function examineInstalled(Findings $findings, array $made): void
    {
        if (!$this->isPluginKnown()) {
            $findings->problem('The plugin was deleted in the Admin Panel, but its files are still there',
                'Run: remove. After that: install');
            return;
        }
        $this->rules->isOn($this->plugin())
            ? $findings->ok('The plugin is switched on')
            : $findings->problem('The plugin is switched off, or it is set up twice',
                'In Admin Panel > Manage > Plugins switch on the plugin and exactly one instance of it.'
                . ' Is there no instance? Then run: remove. After that: install');
        $this->hasBot($made)
            ? $findings->ok('The agent "' . self::USER . '" is active')
            : $findings->problem('The bot account is locked or was deleted',
                'Unlock "' . self::USER . '" in Admin Panel > Agents. If it is gone: remove, then install.');
    }

    /** Nobody else uses the name, or this script has made it already. */
    public function isFree(string $what, array $made): bool
    {
        $found = $what === 'role' ? Role::lookup(array('name' => self::NAME))
            : Staff::lookup(array('username' => self::USER));
        return !$found || (int) $found->getId() === ($made[$what] ?? 0);
    }

    /** Before a change of an installed plugin. */
    public function mustBeUsable(): void
    {
        if ($this->rules === null) {
            throw new SetupError("osTicket {$this->version()} is not supported",
                'Only "remove" works here. Supported are the series ' . implode(', ', OsTicketVersion::series()) . '.');
        }
        if (!$this->isPluginKnown()) {
            throw new SetupError('The plugin was deleted in the Admin Panel, but its files are still there',
                'Run: remove. After that: install');
        }
    }

    /** Read from the database, not from what osTicket still holds in memory. */
    public function hasRole(array $made): bool
    {
        $role = isset($made['role']) ? Role::objects()->filter(array('id' => $made['role']))->first() : null;
        return $role && $role->isEnabled() && !array_filter((array) $role->getPermissionInfo());
    }

    public function hasBot(array $made): bool
    {
        $bot = isset($made['bot']) ? Staff::objects()->filter(array('staff_id' => $made['bot']))->first() : null;
        return $bot && $bot->isActive() && !$bot->isAdmin();
    }

    /** @return array<string, mixed> as the database has them now; osTicket's objects may hold older values */
    public function stored(): array
    {
        return (new Config($this->rules->config($this->plugin())->getNamespace()))->getInfo();
    }

    public function hasSettings(array $made, string $key): bool
    {
        $settings = $this->stored();
        return (int) ($settings['bot_staff_id'] ?? 0) === $made['bot'] && ($settings['reading_key'] ?? '') !== ''
            && !str_contains((string) json_encode($settings), $key);
    }

    /** osTicket ends the whole program without a reason if it cannot start, so this looks first and last. */
    public static function start(string $root): void
    {
        if (!extension_loaded('mysqli')) {
            throw new SetupError('The PHP module "mysqli" is missing, so osTicket cannot be started here',
                'Install it for the command line, for example: sudo apt-get install php-mysql');
        }
        if (!is_readable("$root/include/ost-config.php")) {
            throw new SetupError('This account may not read the settings of osTicket',
                'Run the same command as administrator, with sudo.');
        }
        ob_start();
        register_shutdown_function(static function (): void {
            if (defined('SETUP_LOADED')) {
                return;
            }
            ob_end_clean();
            Record::add('osTicket did not start');
            fwrite(STDERR, "\nsetup: osTicket itself does not start here; nothing was changed\n"
                . "       Next: Open osTicket in a browser. If it shows an error there too, look whether its database is"
                . " running.\n       If it works there, look into the PHP error log of the command line.\n");
            exit(1);
        });
        error_reporting(E_ALL & ~E_WARNING & ~E_NOTICE & ~E_DEPRECATED);
        chdir($root);
        // osTicket reads these although nobody called it over the web.
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $_SERVER['HTTP_HOST'] = 'localhost';
        $_SERVER['REQUEST_METHOD'] = 'GET';
    }

    public function version(): string
    {
        return ltrim(THIS_VERSION, 'v');
    }

    public function address(): string
    {
        global $cfg;
        return rtrim((string) $cfg->getUrl(), '/');
    }

    public function isPluginKnown(): bool
    {
        return isset(PluginManager::allInstalled()[self::PLUGIN]);
    }

    /** @return array<int, string> */
    public function departments(): array
    {
        $names = array();
        foreach (Dept::objects() as $dept) {
            if ($dept->isActive()) {
                $names[(int) $dept->getId()] = (string) $dept->getFullName();
            }
        }
        return $names;
    }

    /** @return int[] the first one is the bot's own department */
    public function chosen(array $names): array
    {
        global $cfg;
        if (!$names) {
            return array((int) $cfg->getDefaultDeptId());
        }
        $known = $this->departments();
        $ids = array();
        foreach ($names as $name) {
            $id = array_search($name, $known, true);
            if ($id === false) {
                throw new SetupError("there is no active department \"$name\"", 'Choose from: ' . implode(', ', $known));
            }
            $ids[] = $id;
        }
        return array_values(array_unique($ids));
    }

    /** A role without a single permission: for reading and notes the plugin needs none. */
    public function addRole(): int
    {
        $role = Role::__create(array('name' => self::NAME, 'flags' => 1, 'permissions' => array(),
            'notes' => 'Made by the setup of the AI Bridge.'), $errors);
        return (int) $role->getId();
    }

    public function addBot(int $role, array $departments, string $email): int
    {
        $errors = array();
        // Empty fields are named, because osTicket reads them without asking whether they exist.
        $fields = array('username' => self::USER, 'firstname' => 'Support', 'lastname' => 'Agent (AI)',
            'email' => $email, 'dept_id' => array_shift($departments), 'role_id' => $role, 'islocked' => null,
            'phone' => '', 'phone_ext' => '', 'mobile' => '', 'backend' => '', 'perms' => array(),
            'notes' => 'Used by the AI Bridge. Nobody signs in with it.', 'welcome_email' => '', 'passwd1' => '',
            // Absent agents get no mail and no tickets. The bridge works all the same.
            'onvacation' => '1', 'dept_access' => $departments,
            'dept_access_role' => array_fill_keys($departments, $role));
        $bot = Staff::create(array('isadmin' => 0));
        if (!$bot->update($fields, $errors)) {
            throw new SetupError('the bot account was refused: ' . implode('; ', self::texts($errors)),
                'Try another address with --email, then run the same command again.');
        }
        return (int) $bot->getId();
    }

    /** As the settings page sends it: a box that is not ticked is not sent at all. */
    public function configure(array $settings, array $ticks): void
    {
        if (!$this->isPluginKnown()) {
            (new PluginManager())->install(self::PLUGIN);
        }
        $errors = array();
        $vars = $settings + array('name' => 'Support agent', 'isactive' => '1', 'notes' => '')
            + ($ticks ? array('_field-checkboxes' => $ticks) : array());
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = $vars;
        $saved = $this->rules->save($this->plugin(), $vars, $errors);
        $_SERVER['REQUEST_METHOD'] = 'GET';
        if (!$saved || $errors) {
            throw new SetupError('the settings were refused: ' . implode('; ', self::texts($errors)),
                'Change the named value, then run the same command again.');
        }
    }

    /** @return array{0: array<string, string>, 1: string[]} settings and ticked boxes, as "configure" wants them */
    public function settings(): array
    {
        $config = $this->rules->config($this->plugin());
        $settings = $ticks = array();
        foreach ($config->getOptions() as $name => $field) {
            if ($field instanceof BooleanField) {
                $config->get($name) && $ticks[] = $name;
            } elseif (!($field instanceof SectionBreakField)) {
                $settings[$name] = (string) $config->get($name);
            }
        }
        return array($settings, $ticks);
    }

    public function remove(array $made): void
    {
        global $thisstaff;
        $errors = array();
        if ($this->isPluginKnown() && $this->plugin()->uninstall($errors) === false) {
            throw new SetupError('osTicket did not remove the plugin',
                'Remove it in Admin Panel > Manage > Plugins, then run the same command again.');
        }
        $bot = isset($made['bot']) ? Staff::lookup($made['bot']) : null;
        if ($bot && $bot->getUserName() === self::USER) {
            // osTicket lets nobody delete the own account, so the person who deletes is an administrator.
            $thisstaff = Staff::objects()->filter(array('isadmin' => 1, 'isactive' => 1))->first();
            if (!$bot->delete()) {
                throw new SetupError('osTicket did not delete the bot account',
                    'Delete the agent "support-agent" in Admin Panel > Agents, then run the same command again.');
            }
        }
        $role = isset($made['role']) ? Role::lookup($made['role']) : null;
        if ($role && $role->getName() === self::NAME && !$role->delete()) {
            echo "The role \"" . self::NAME . "\" is used by somebody else and stays.\n";
        }
    }

    private function plugin(): Plugin
    {
        // Only "remove" gets here with an unknown series; everything else stops before.
        return ($this->rules ?? OsTicketVersion::newest())->plugin(self::PLUGIN) ?: throw new SetupError('osTicket did not take the plugin',
            'Look into the PHP error log for lines with "ai-bridge", then run the same command again.');
    }

    /** @return string[] */
    private static function texts(array $errors): array
    {
        $texts = array();
        array_walk_recursive($errors, static function ($text) use (&$texts) {
            $texts[] = (string) $text;
        });
        return array_values(array_unique($texts)) ?: array('no reason given');
    }
}

final class Setup
{
    public function __construct(private readonly Options $options, private readonly Place $place,
        private readonly Helpdesk $helpdesk)
    {
    }

    public function check(): void
    {
        $this->examine();
        // Damaged files first: osTicket 1.16 shows such a plugin as switched off, which would mislead.
        if (isset($this->place->made()['finished']) && $this->place->isComplete()) {
            $findings = new Findings();
            $this->helpdesk->examineInstalled($findings, $this->place->made());
            $findings->settle('Solve the points marked with X, then run the same command again.');
        }
        echo "\n" . match (true) {
            !$this->place->isOurs() => "Everything is ready. Next: install\n",
            !isset($this->place->made()['finished']) =>
                "An installation was started and not finished. To go on: install\n",
            !$this->place->isComplete() => "The files of the plugin are not those of this package. To repair or"
                . " update them: install\n",
            default => "The plugin is installed. For a new connection code: new-code\n",
        };
    }

    private function examine(): void
    {
        echo "Looking at osTicket at {$this->helpdesk->address()}\n";
        $findings = new Findings();
        $this->place->examine($findings);
        $this->helpdesk->examine($findings, !$this->place->isOurs());
        $this->helpdesk->examineArticles($findings);
        $this->helpdesk->examineMail($findings);
        if (str_starts_with(strtolower($this->helpdesk->address()), 'https://')) {
            $findings->ok('osTicket uses HTTPS');
        } elseif ($this->options->has('plain-http')) {
            $findings->warning('osTicket has no HTTPS: the key travels unprotected',
                'Use this only for a test on one computer.');
        } else {
            $findings->problem("The address of osTicket is {$this->helpdesk->address()}, without HTTPS",
                'Set the right address in Admin Panel > Settings > System > Helpdesk URL.'
                . ' For a test on one computer add: --plain-http');
        }
        $findings->settle('Solve the points marked with X, then run the same command again.');
    }

    public function install(): void
    {
        $this->examine();
        if (isset($this->place->made()['finished'])) {
            $this->helpdesk->mustBeUsable();
            if (!$this->place->isComplete()) {
                echo "\nThe files of the plugin are not those of this package. They are copied again; settings stay.\n";
                $this->confirm();
                $this->step('files', 'The files of the plugin are copied and complete',
                    fn() => $this->place->isReady(), fn() => $this->place->copy(), fn() => $this->place->isComplete());
                return;
            }
            echo "\nThe plugin is installed already, so nothing was changed. For a new connection code: new-code\n";
            return;
        }
        $allowed = $this->addresses();
        $departments = $this->helpdesk->chosen($this->options->all('department'));
        $url = $this->helpdesk->address();
        $plain = $this->options->has('plain-http');
        $names = array_intersect_key($this->helpdesk->departments(), array_flip($departments));
        echo "\nThis will be added:\n  - the plugin in {$this->place->plugin}\n"
            . "  - the agent \"support-agent\" without a password and without permissions\n"
            . '  - it sees tickets of: ' . implode(', ', $names) . "\n  - connections only from: $allowed\n"
            . "Customer replies and changes of tickets stay off.\n";
        $this->confirm();
        echo "\n";
        $this->step('files', 'The files of the plugin are copied and complete',
            fn() => $this->place->isReady(), fn() => $this->place->copy(), fn() => $this->place->isComplete());
        $this->step('role', 'A role without any permission is there',
            fn() => $this->place->isComplete() && $this->helpdesk->isFree('role', $this->place->made()),
            fn() => $this->made('role', fn() => $this->helpdesk->addRole()),
            fn() => $this->helpdesk->hasRole($this->place->made()));
        $this->step('bot', 'The agent "support-agent" is there, without a password',
            fn() => $this->helpdesk->hasRole($this->place->made())
                && $this->helpdesk->isFree('bot', $this->place->made()),
            fn() => $this->made('bot', fn(array $made) =>
                $this->helpdesk->addBot($made['role'], $departments, $this->email($url))),
            fn() => $this->helpdesk->hasBot($this->place->made()));
        $made = $this->place->made();
        $key = self::key();
        $settings = array('bot_staff_id' => (string) ($made['bot'] ?? 0), 'reading_key' => $key,
            'reading_key_next' => '', 'action_key' => '', 'action_key_next' => '', 'allowed_ips' => $allowed,
            'custom_fields' => '', 'vip_field' => '', 'hold_field' => '', 'max_attachment_mb' => '25');
        $this->step('settings', 'The settings are stored, the key only as a hash',
            fn() => $this->helpdesk->hasBot($made) && $this->place->isComplete(),
            fn() => $this->helpdesk->configure($settings, $plain ? array() : array('require_https')),
            fn() => $this->helpdesk->hasSettings($made, $key));
        $this->place->remember($made + array('finished' => 1));
        $this->show($key);
    }

    /** Looks first, works then, looks again: a step whose precondition is not met does nothing. */
    private function step(string $name, string $done, callable $ready, callable $work, callable $verify): void
    {
        if (!$ready()) {
            throw new SetupError("the step \"$name\" was not started, because something it needs is missing",
                'See what is missing with: check. Then run the same command again; finished steps are not repeated.');
        }
        $work();
        if (!$verify()) {
            throw new SetupError("the step \"$name\" did not have the expected result",
                'Run the same command again. If it stops here again, take everything back with: remove');
        }
        $this->done($done, "step $name done");
    }

    /** Makes something once and remembers its number, so that "remove" finds it. */
    private function made(string $name, callable $work): void
    {
        $made = $this->place->made();
        if (!isset($made[$name])) {
            $this->place->remember(array($name => $work($made)) + $made);
        }
    }

    /** Said only after the step was verified. */
    private function done(string $what, string $record): void
    {
        Record::add($record);
        echo "  ok  $what\n";
    }

    public function newCode(): void
    {
        $this->change(function (array $settings): array {
            $settings['reading_key'] = self::key();
            $settings['reading_key_next'] = '';
            return $settings;
        }, true);
    }

    public function allow(): void
    {
        $this->change(function (array $settings): array {
            $all = array_filter(array_map('trim', explode(',', $settings['allowed_ips'] . ',' . $this->addresses())));
            $settings['allowed_ips'] = implode(', ', array_unique($all));
            return $settings;
        }, false);
        $this->done('The address is allowed. Next, on the other computer: support-agent doctor', 'address allowed');
    }

    public function remove(): void
    {
        if (!$this->place->isOurs()) {
            throw new SetupError('this script installed nothing here',
                'Check --web-root. A plugin that was installed by hand is removed in Admin Panel > Manage > Plugins.');
        }
        echo "This removes the plugin, its settings and the agent \"support-agent\". Notes in tickets stay.\n";
        $this->confirm();
        $this->helpdesk->remove($this->place->made());
        $this->place->delete();
        if ($this->helpdesk->isPluginKnown() || file_exists($this->place->plugin)) {
            throw new SetupError('something is left of the plugin', 'Run the same command again.');
        }
        $this->done('Everything that this script made is gone', 'removed');
    }

    private function change(callable $work, bool $showKey): void
    {
        if (!isset($this->place->made()['finished'])) {
            throw new SetupError('the plugin is not installed by this script', 'Install it first with: install');
        }
        $this->helpdesk->mustBeUsable();
        $before = $this->helpdesk->stored();
        list($settings, $ticks) = $this->helpdesk->settings();
        $settings = $work($settings);
        $this->helpdesk->configure($settings, $ticks);
        $after = $this->helpdesk->stored();
        $isNew = ($after['reading_key'] ?? '') !== ($before['reading_key'] ?? '');
        if (($after['allowed_ips'] ?? '') !== $settings['allowed_ips'] || $isNew !== $showKey) {
            throw new SetupError('osTicket did not store the settings', 'Run the same command again.');
        }
        if ($showKey) {
            $this->show($settings['reading_key']);
        }
    }

    private static function key(): string
    {
        return bin2hex(random_bytes(32));
    }

    private function addresses(): string
    {
        $given = implode(', ', $this->options->all('allow'));
        if ($given === '') {
            // Whoever works over SSH usually sits at the computer that will connect.
            $here = explode(' ', (string) getenv('SSH_CLIENT'))[0];
            $given = $this->ask('Address of the computer with Claude, as this server sees it', $here);
        }
        $items = array_values(array_filter(array_map('trim', explode(',', $given)), 'strlen'));
        foreach ($items as $item) {
            if (!self::isSmall($item)) {
                throw new SetupError("--allow: \"$item\" is no single address or small network",
                    'Use an address such as 192.0.2.10, or a network of at most 65,536 addresses such as 192.0.2.0/24.');
            }
        }
        return $items ? implode(', ', $items) : throw new SetupError('an address is needed',
            'Add --allow with the address of the computer with Claude, as this server sees it.');
    }

    /** An address, or a network of at most 65,536 addresses (IPv4) or one site (IPv6). */
    private static function isSmall(string $item): bool
    {
        list($address, $bits) = explode('/', $item, 2) + array(1 => null);
        $shortest = str_contains($address, ':') ? 48 : 16;
        return filter_var($address, FILTER_VALIDATE_IP) !== false
            && ($bits === null || (ctype_digit($bits) && $bits >= $shortest && $bits <= ($shortest === 48 ? 128 : 32)));
    }

    private function email(string $url): string
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        $host = str_contains($host, '.') && !filter_var($host, FILTER_VALIDATE_IP) ? $host : 'example.org';
        return $this->options->one('email') ?: $this->ask('E-mail address of the bot account', "support-agent@$host");
    }

    private function show(string $key): void
    {
        $code = json_encode(array('v' => 1, 'url' => $this->helpdesk->address() . '/api/ai-bridge/v1', 'key' => $key),
            JSON_UNESCAPED_SLASHES);
        echo "\nConnection code. Treat it like a password: it is shown only once.\n\n  saf1."
            . rtrim(strtr(base64_encode($code), '+/', '-_'), '=')
            . "\n\nNext: paste it into the setup program on the computer with Claude.\n";
    }

    private function ask(string $question, string $default): string
    {
        if ($this->options->has('yes') || !stream_isatty(STDIN)) {
            return $default;
        }
        echo $question . ($default === '' ? ': ' : " [$default]: ");
        return trim((string) fgets(STDIN)) ?: $default;
    }

    private function confirm(): void
    {
        if ($this->options->has('yes')) {
            return;
        }
        echo 'Continue? [y/N] ';
        if (!in_array(strtolower(trim((string) fgets(STDIN))), array('y', 'yes'), true)) {
            throw new SetupError('stopped, nothing was changed', 'Run the same command again whenever you want.');
        }
    }
}

$commands = array('check' => 'check', 'install' => 'install', 'new-code' => 'newCode', 'allow' => 'allow',
    'remove' => 'remove');
$command = $argv[1] ?? '';
if (in_array($command, array('help', '--help', '-h'), true)) {
    echo USAGE;
    exit(0);
}
if (!isset($commands[$command])) {
    fwrite(STDERR, ($command === '' ? '' : "setup: there is no command \"$command\"\n\n") . USAGE);
    exit(2);
}
try {
    $options = new Options(array_slice($argv, 2));
    $place = new Place($options->one('web-root'));
    Helpdesk::start($place->root);
    // osTicket expects to be loaded outside of any function: it declares its globals there.
    require $place->root . '/main.inc.php';
    foreach (array('ticket', 'staff', 'role', 'dept', 'plugin', 'forms', 'dynamic_forms', 'email', 'faq') as $class) {
        require_once INCLUDE_DIR . "class.$class.php";
    }
    define('SETUP_LOADED', true);
    ob_end_clean();
    require __DIR__ . '/versions/version.php';
    $helpdesk = new Helpdesk();
    Record::add("$command: osTicket {$helpdesk->version()}, PHP " . PHP_VERSION);
    (new Setup($options, $place, $helpdesk))->{$commands[$command]}();
    Record::add('done');
} catch (SetupError $error) {
    Record::add('stopped at line ' . $error->getLine());
    fwrite(STDERR, "\nsetup: {$error->getMessage()}\n       Next: $error->next\n");
    exit(1);
} catch (Throwable $error) {
    // The message can hold parts of a query or a setting.
    $what = sprintf('%s in %s:%d', get_class($error), basename($error->getFile()), $error->getLine());
    Record::add("failed: $what");
    fwrite(STDERR, "\nsetup: unexpected $what\n       Next: run the same command again, or take it back with: remove.\n"
        . '       If it happens again, report it with the file ' . __DIR__
        . "/setup.log; it holds no key and no address.\n");
    exit(1);
}
