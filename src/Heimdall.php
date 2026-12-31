<?php

namespace PeterSowah\Heimdall;

use PeterSowah\Heimdall\Jobs\RunDnsCheck;
use PeterSowah\Heimdall\Jobs\RunSslCheck;
use PeterSowah\Heimdall\Jobs\RunUptimeCheck;
use PeterSowah\Heimdall\Jobs\RunWhoisCheck;
use PeterSowah\Heimdall\Models\Domain;

class Heimdall
{
    protected static $authUsing;

    public static function auth(callable $callback): void
    {
        static::$authUsing = $callback;
    }

    public static function check($user): bool
    {
        return (static::$authUsing ?? fn ($user) => app()->environment('local'))($user);
    }

    public static function dispatchChecks(Domain $domain, bool $frequent = true, bool $expiry = true): void
    {
        $timestamps = [];

        if ($frequent) {
            RunUptimeCheck::dispatch($domain);
            RunDnsCheck::dispatch($domain);
            $timestamps['last_checked_at'] = now();
        }

        if ($expiry) {
            RunSslCheck::dispatch($domain);
            RunWhoisCheck::dispatch($domain);
            $timestamps['last_expiry_checked_at'] = now();
        }

        if ($timestamps !== []) {
            $domain->forceFill($timestamps)->saveQuietly();
        }
    }
}
