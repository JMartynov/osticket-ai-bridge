<?php
// SPDX-License-Identifier: GPL-2.0-only
// osticket-ai-bridge: entry point. osTicket loads this file on every page, so it only registers
// the addresses; everything else is loaded when one of them is called.

require_once INCLUDE_DIR . 'class.plugin.php';
require_once __DIR__ . '/config.php';

class AiBridgePlugin extends Plugin
{
    public $config_class = 'AiBridgeConfig';

    /** @var AiBridgeConfig[] settings of every enabled instance; 1.16.6 knows only one */
    private static array $configs = array();

    /** osTicket 1.17 and later: two sets of settings would make it unclear which keys count. */
    public function isMultiInstance()
    {
        return false;
    }

    public function bootstrap()
    {
        self::$configs[] = $this->getConfig();
        if (count(self::$configs) === 1) {
            Signal::connect('api', array('AiBridgePlugin', 'register'));
        }
    }

    public static function register($dispatcher)
    {
        require_once __DIR__ . '/api/router.php';
        $configs = self::$configs;
        // An object with a method, because 1.17.9 and 1.18.5 call access() on a class name.
        $entry = new class ($configs) {
            public function __construct(private array $configs)
            {
            }

            public function handle(string $path): void
            {
                (new AiBridge\Router($this->configs))->handle($path);
            }
        };
        $dispatcher->append(url(AiBridge\Router::pattern(), array($entry, 'handle')));
    }
}
