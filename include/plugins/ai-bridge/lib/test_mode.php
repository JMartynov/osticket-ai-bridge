<?php
// SPDX-License-Identifier: GPL-2.0-only
// osticket-ai-bridge: test mode of the development stands. A release has no folder dev-only/.

namespace AiBridge;

final class TestMode
{
    public static function isOn(): bool
    {
        return getenv('OSTICKET_TEST_MODE') === '1' && is_file(self::file());
    }

    public static function file(): string
    {
        return dirname(__DIR__) . '/dev-only/test_endpoints.php';
    }
}
