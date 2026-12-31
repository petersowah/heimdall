<?php

use Orchestra\Testbench\Factories\UserFactory;
use PeterSowah\Heimdall\Jobs\RunDnsCheck;
use PeterSowah\Heimdall\Models\Check;
use PeterSowah\Heimdall\Models\Domain;
use PeterSowah\Heimdall\Services\Checkers\DnsCheckerService;
use PeterSowah\Heimdall\Services\Notifications\EmailNotificationService;
use PeterSowah\Heimdall\Services\Notifications\SlackNotificationService;
use PeterSowah\Heimdall\Services\Notifications\TelegramNotificationService;

beforeEach(function () {
    $user = UserFactory::new()->create();
    $this->domain = Domain::create(['user_id' => $user->id, 'name' => 'example.com', 'is_active' => true, 'notify_dns' => true]);
});

function dnsNotifiers(?string $expectedAlert): array
{
    return array_map(function ($class) use ($expectedAlert) {
        $mock = Mockery::mock($class);
        $expectedAlert
            ? $mock->shouldReceive('send')->once()->withArgs(fn ($domain, $type) => $type === $expectedAlert)
            : $mock->shouldReceive('send')->never();

        return $mock;
    }, [SlackNotificationService::class, TelegramNotificationService::class, EmailNotificationService::class]);
}

it('passes the last good snapshot to the checker', function () {
    Check::create(['domain_id' => $this->domain->id, 'type' => 'dns', 'status' => 'ok', 'checked_at' => now(), 'raw_data' => ['fingerprint' => ['A 1.1.1.1']]]);
    Check::create(['domain_id' => $this->domain->id, 'type' => 'dns', 'status' => 'error', 'checked_at' => now(), 'raw_data' => []]);

    $checker = Mockery::mock(DnsCheckerService::class);
    $checker->shouldReceive('check')->once()
        ->withArgs(fn ($domain, $previous) => $previous === ['fingerprint' => ['A 1.1.1.1']])
        ->andReturn(['status' => 'ok', 'value' => 1, 'message' => 'ok', 'raw_data' => ['fingerprint' => ['A 1.1.1.1'], 'changed' => false]]);

    (new RunDnsCheck($this->domain))->handle($checker, ...dnsNotifiers(null));
});

it('sends a dns_changed alert when records change', function () {
    $checker = Mockery::mock(DnsCheckerService::class);
    $checker->shouldReceive('check')->once()->andReturn([
        'status' => 'warning', 'value' => 1, 'message' => 'DNS records changed: added A 2.2.2.2',
        'raw_data' => ['fingerprint' => ['A 2.2.2.2'], 'changed' => true, 'added' => ['A 2.2.2.2'], 'removed' => []],
    ]);

    (new RunDnsCheck($this->domain))->handle($checker, ...dnsNotifiers('dns_changed'));
});
