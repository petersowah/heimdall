<?php

namespace PeterSowah\Heimdall\Jobs;

use Carbon\Carbon;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use PeterSowah\Heimdall\Models\Check;
use PeterSowah\Heimdall\Models\Domain;
use PeterSowah\Heimdall\Services\Checkers\DnsCheckerService;
use PeterSowah\Heimdall\Services\Notifications\EmailNotificationService;
use PeterSowah\Heimdall\Services\Notifications\SlackNotificationService;
use PeterSowah\Heimdall\Services\Notifications\TelegramNotificationService;

class RunDnsCheck implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly Domain $domain) {}

    public function handle(
        DnsCheckerService $checker,
        SlackNotificationService $slack,
        TelegramNotificationService $telegram,
        EmailNotificationService $email
    ): void {
        if (! $this->domain->is_active) {
            return;
        }

        $previous = $this->domain->checks()
            ->where('type', 'dns')
            ->whereIn('status', ['ok', 'warning'])
            ->latest('id')
            ->value('raw_data');

        $result = $checker->check($this->domain, is_string($previous) ? json_decode($previous, true) : $previous);

        Check::create([
            'domain_id' => $this->domain->id,
            'type' => 'dns',
            'status' => $result['status'],
            'checked_at' => now(),
            'value' => $result['value'],
            'message' => $result['message'],
            'raw_data' => $result['raw_data'],
        ]);

        if (! $this->domain->notify_dns) {
            return;
        }

        $channels = ['slack' => $slack, 'telegram' => $telegram, 'email' => $email];

        if ($result['raw_data']['changed'] ?? false) {
            $this->deliverChange($channels, array_keys($channels), $result['message'], now()->toIso8601String());

            return;
        }

        $this->retryPendingChange($channels);

        if (in_array($result['status'], ['critical', 'error'])) {
            $alertType = "dns_{$result['status']}";

            $slack->send($this->domain, $alertType, $result['message']);
            $telegram->send($this->domain, $alertType, $result['message']);
            $email->send($this->domain, $alertType, $result['message']);
        }
    }

    protected function deliverChange(array $channels, array $names, string $message, string $since): void
    {
        $failed = [];

        foreach ($names as $name) {
            $channel = $channels[$name] ?? null;

            if ($channel === null) {
                continue;
            }

            if (! $channel->send($this->domain, 'dns_changed', $message) && $channel->isConfigured($this->domain)) {
                $failed[] = $name;
            }
        }

        $this->domain->forceFill([
            'pending_dns_notifications' => $failed === [] ? null : [
                'message' => $message,
                'channels' => $failed,
                'since' => $since,
            ],
        ])->save();
    }

    protected function retryPendingChange(array $channels): void
    {
        $pending = $this->domain->pending_dns_notifications;

        if (! is_array($pending) || empty($pending['channels']) || empty($pending['message'])) {
            return;
        }

        $since = Carbon::parse($pending['since'] ?? now());
        $hours = max(1, (int) config('heimdall.alert_cooldown_hours', 24));

        if ($since->lt(now()->subHours($hours))) {
            $this->domain->forceFill(['pending_dns_notifications' => null])->save();

            return;
        }

        $this->deliverChange($channels, $pending['channels'], $pending['message'], $since->toIso8601String());
    }
}
