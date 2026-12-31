<?php

namespace PeterSowah\Heimdall\Jobs;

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

        if ($result['raw_data']['changed'] ?? false) {
            $slack->send($this->domain, 'dns_changed', $result['message']);
            $telegram->send($this->domain, 'dns_changed', $result['message']);
            $email->send($this->domain, 'dns_changed', $result['message']);

            return;
        }

        if (in_array($result['status'], ['critical', 'error'])) {
            $alertType = "dns_{$result['status']}";

            $slack->send($this->domain, $alertType, $result['message']);
            $telegram->send($this->domain, $alertType, $result['message']);
            $email->send($this->domain, $alertType, $result['message']);
        }
    }
}
