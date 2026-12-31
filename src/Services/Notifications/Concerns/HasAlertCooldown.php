<?php

namespace PeterSowah\Heimdall\Services\Notifications\Concerns;

use PeterSowah\Heimdall\Models\Domain;

trait HasAlertCooldown
{
    public const EVENT_ALERTS = ['uptime_critical', 'uptime_resolved', 'dns_changed'];

    protected function isOnCooldown(Domain $domain, string $channel, string $alertType): bool
    {
        if (in_array($alertType, self::EVENT_ALERTS, true)) {
            return false;
        }

        return $domain->alertLogs()
            ->where('channel', $channel)
            ->where('alert_type', $alertType)
            ->where('sent_at', '>=', now()->subHours((int) config('heimdall.alert_cooldown_hours', 24)))
            ->exists();
    }
}
