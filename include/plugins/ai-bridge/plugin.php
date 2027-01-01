<?php
// SPDX-License-Identifier: GPL-2.0-only
// Copyright (c) 2026 JMartynov and contributors
// osticket-ai-bridge: manifest read by osTicket.

return array(
    'id' => 'ai-bridge:osticket',
    'version' => '1.3.0',
    'ost_version' => '1.16',
    'name' => 'AI Bridge',
    'author' => 'Support Agent Framework',
    'description' => 'HTTP/JSON bridge for the Support Agent Framework: reading and internal notes. '
        . 'Customer replies and field changes are off until an administrator enables them.',
    'url' => 'https://github.com/JMartynov/osticket-ai-bridge',
    'plugin' => 'class.AiBridgePlugin.php:AiBridgePlugin',
);
