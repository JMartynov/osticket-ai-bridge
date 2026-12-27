<?php
// SPDX-License-Identifier: GPL-2.0-only
// osticket-ai-bridge: addresses, networks and the way through a reverse proxy.

namespace AiBridge;

final class Network
{
    private const PRIVATE = array('127.0.0.0/8', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '::1', 'fc00::/7');

    private const SHORTEST_PREFIX = 7;

    /** @return string[] */
    public static function items(string $list): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $list)), 'strlen'));
    }

    public static function isValid(string $network): bool
    {
        return self::parse($network) !== null;
    }

    public static function contains(array $networks, string $address): bool
    {
        $wanted = self::binary($address);
        foreach ($networks as $network) {
            $parsed = self::parse($network);
            if ($wanted !== null && $parsed !== null && self::inside($wanted, ...$parsed)) {
                return true;
            }
        }
        return false;
    }

    public static function isPrivate(string $address): bool
    {
        return self::contains(self::PRIVATE, $address);
    }

    /** "*" or a network too large for a proxy, also half of all addresses: then a caller could choose the own address. */
    public static function trustsEverybody(array $networks): bool
    {
        foreach ($networks as $network) {
            $parsed = self::parse($network);
            if ($network === '*' || ($parsed !== null && $parsed[1] < self::SHORTEST_PREFIX)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The direct connection. osTicket replaces REMOTE_ADDR by the address a trusted proxy names;
     * newer versions keep the original, in older ones only the web server's own variable has it.
     */
    public static function peer(array $server): string
    {
        return (string) ($server['OSTICKET_PROXY_PEER'] ?? (getenv('REMOTE_ADDR') ?: ''));
    }

    /** Whether the caller used HTTPS; the proxy's header counts only from a trusted proxy. */
    public static function isHttps(array $server, string $peer, array $proxies): bool
    {
        $own = strtolower((string) ($server['HTTPS'] ?? ''));
        if ($own !== '' && $own !== 'off') {
            return true;
        }
        return strtolower(trim((string) ($server['HTTP_X_FORWARDED_PROTO'] ?? ''))) === 'https'
            && !self::trustsEverybody($proxies) && self::contains($proxies, $peer);
    }

    /** @return array{0: string, 1: int}|null */
    private static function parse(string $network): ?array
    {
        $parts = explode('/', $network);
        $address = self::binary($parts[0]);
        if ($address === null || count($parts) > 2) {
            return null;
        }
        $bits = strlen($address) * 8;
        if (!isset($parts[1])) {
            return array($address, $bits);
        }
        return ctype_digit($parts[1]) && (int) $parts[1] <= $bits ? array($address, (int) $parts[1]) : null;
    }

    private static function binary(string $address): ?string
    {
        $binary = filter_var($address, FILTER_VALIDATE_IP) ? inet_pton($address) : false;
        if ($binary === false) {
            return null;
        }
        // An IPv4 address in IPv6 form (::ffff:192.0.2.1) is the IPv4 address.
        return strncmp($binary, str_repeat("\0", 10) . "\xff\xff", 12) === 0 ? substr($binary, 12) : $binary;
    }

    private static function inside(string $address, string $network, int $bits): bool
    {
        if (strlen($address) !== strlen($network)) {
            return false;
        }
        $bytes = intdiv($bits, 8);
        if (strncmp($address, $network, $bytes) !== 0) {
            return false;
        }
        $rest = $bits % 8;
        $mask = (0xff << (8 - $rest)) & 0xff;
        return $rest === 0 || (ord($address[$bytes]) & $mask) === (ord($network[$bytes]) & $mask);
    }
}
