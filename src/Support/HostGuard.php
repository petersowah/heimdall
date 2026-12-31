<?php

namespace PeterSowah\Heimdall\Support;

class HostGuard
{
    public const HOSTNAME_PATTERN = '/^(?=.{1,253}$)(?!-)[a-z0-9-]{1,63}(?<!-)(\.(?!-)[a-z0-9-]{1,63}(?<!-))*\.(?:[a-z]{2,63}|xn--[a-z0-9-]{1,59}(?<!-))$/i';

    public const BLOCKED_RANGES = [
        '0.0.0.0/8',
        '100.64.0.0/10',
        '192.0.0.0/24',
        '192.0.2.0/24',
        '198.18.0.0/15',
        '198.51.100.0/24',
        '203.0.113.0/24',
        '224.0.0.0/4',
        '240.0.0.0/4',
        '::/128',
        '::ffff:0:0/96',
        '64:ff9b::/96',
        '64:ff9b:1::/48',
        '100::/64',
        '2001::/32',
        '2001:db8::/32',
        '2002::/16',
        'fc00::/7',
        'fe80::/10',
        'ff00::/8',
    ];

    protected static $resolver = null;

    public static function resolveUsing(?callable $resolver): void
    {
        static::$resolver = $resolver;
    }

    public static function isValidHostname(string $host): bool
    {
        return (bool) preg_match(self::HOSTNAME_PATTERN, $host);
    }

    public static function isAllowed(string $host): bool
    {
        if (config('heimdall.allow_private_hosts', false)) {
            return true;
        }

        $literal = self::ipLiteral($host);

        if ($literal !== null) {
            return self::isPublicAddress($literal);
        }

        if (! self::isValidHostname($host)) {
            return false;
        }

        $addresses = self::resolve($host);

        if ($addresses === []) {
            return true;
        }

        foreach ($addresses as $address) {
            if (! self::isPublicAddress($address)) {
                return false;
            }
        }

        return true;
    }

    public static function allowedAddresses(string $host): array
    {
        $literal = self::ipLiteral($host);

        if ($literal !== null) {
            if (! config('heimdall.allow_private_hosts', false) && ! self::isPublicAddress($literal)) {
                throw new HostNotAllowedException("Host {$host} is a private or reserved address");
            }

            return [$literal];
        }

        if (config('heimdall.allow_private_hosts', false)) {
            return self::resolve($host);
        }

        if (! self::isValidHostname($host)) {
            throw new HostNotAllowedException("Host {$host} is not a valid hostname");
        }

        $addresses = self::resolve($host);

        if ($addresses === []) {
            throw new HostNotAllowedException("Could not resolve host {$host}");
        }

        foreach ($addresses as $address) {
            if (! self::isPublicAddress($address)) {
                throw new HostNotAllowedException("Host {$host} resolves to a private or reserved address");
            }
        }

        return $addresses;
    }

    public static function isPublicAddress(string $address): bool
    {
        $address = trim($address, '[]');

        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        foreach (self::BLOCKED_RANGES as $range) {
            if (self::inRange($address, $range)) {
                return false;
            }
        }

        return true;
    }

    public static function ipLiteral(string $host): ?string
    {
        $host = trim($host, '[]');

        return filter_var($host, FILTER_VALIDATE_IP) !== false ? $host : null;
    }

    public static function formatForUrl(string $address): string
    {
        return str_contains($address, ':') ? "[{$address}]" : $address;
    }

    protected static function inRange(string $address, string $range): bool
    {
        [$subnet, $bits] = explode('/', $range);

        $addressBin = @inet_pton($address);
        $subnetBin = @inet_pton($subnet);

        if ($addressBin === false || $subnetBin === false || strlen($addressBin) !== strlen($subnetBin)) {
            return false;
        }

        $bits = (int) $bits;
        $fullBytes = intdiv($bits, 8);

        if (strncmp($addressBin, $subnetBin, $fullBytes) !== 0) {
            return false;
        }

        $remaining = $bits % 8;

        if ($remaining === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $remaining)) & 0xFF;

        return (ord($addressBin[$fullBytes]) & $mask) === (ord($subnetBin[$fullBytes]) & $mask);
    }

    protected static function resolve(string $host): array
    {
        if (static::$resolver !== null) {
            return array_values((static::$resolver)($host));
        }

        $addresses = [];

        foreach ([DNS_A, DNS_AAAA] as $type) {
            $records = @dns_get_record($host, $type);

            foreach ($records ?: [] as $record) {
                $addresses[] = $record['ip'] ?? $record['ipv6'] ?? null;
            }
        }

        return array_values(array_unique(array_filter($addresses)));
    }
}
