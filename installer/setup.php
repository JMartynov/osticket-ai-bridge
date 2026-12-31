<?php
// SPDX-License-Identifier: GPL-2.0-only
// Start of the setup. This file uses only old PHP, so that an old PHP gets a clear answer
// instead of a syntax error. The work is done in program.php.

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}
if (PHP_VERSION_ID < 80100) {
    fwrite(STDERR, "\nsetup: PHP " . PHP_VERSION . " is too old; nothing was changed\n"
        . "       Next: Use PHP 8.1 or later. If it is installed next to this one, start it by its name, for example:"
        . " sudo php8.3 setup.php check\n");
    exit(1);
}
require __DIR__ . '/program.php';
