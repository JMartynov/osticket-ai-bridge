<?php
// SPDX-License-Identifier: GPL-2.0-only
// osticket-ai-bridge: keyed hashes. The key comes from osTicket's own random installation secret, so
// there is nothing extra to store; the purpose keeps the hashes of different uses apart.

namespace AiBridge;

final class Secret
{
    public static function hash(string $purpose, array $data): string
    {
        $key = hash_hmac('sha256', "osticket-ai-bridge/$purpose", (string) SECRET_SALT, true);
        return hash_hmac('sha256', json_encode($data, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), $key);
    }

    public static function installationId(): string
    {
        return substr(self::hash('installation', array(DBNAME, TABLE_PREFIX)), 0, 16);
    }
}
