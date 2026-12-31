<?php

namespace PeterSowah\Heimdall\Support;

class HostGuard
{
    public const HOSTNAME_PATTERN = '/^(?=.{1,253}$)(?!-)[a-z0-9-]{1,63}(?<!-)(\.(?!-)[a-z0-9-]{1,63}(?<!-))*\.[a-z]{2,63}$/i';

    public static function isValidHostname(string $host): bool
    {
        return (bool) preg_match(self::HOSTNAME_PATTERN, $host);
    }

    public static function isAllowed(string $host): bool
    {
        if (config('heimdall.allow_private_hosts', false)) {
            return true;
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

    public static function isPublicAddress(string $address): bool
    {
        return filter_var(
            $address,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
        ) !== false;
    }

    protected static function resolve(string $host): array
    {
        $addresses = [];

        foreach ([DNS_A, DNS_AAAA] as $type) {
            $records = @dns_get_record($host, $type);

            foreach ($records ?: [] as $record) {
                $addresses[] = $record['ip'] ?? $record['ipv6'] ?? null;
            }
        }

        return array_values(array_filter($addresses));
    }
}
