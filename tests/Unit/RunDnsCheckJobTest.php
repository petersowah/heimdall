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
            ? $mock->shouldReceive('send')->once()->withArgs(fn ($domain, $type) => $type === $expectedAlert)->andReturn(true)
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

function dnsChannel(string $class, array $sendResults, bool $configured = true): object
{
    $mock = Mockery::mock($class);
    $sendResults === []
        ? $mock->shouldReceive('send')->never()
        : $mock->shouldReceive('send')->times(count($sendResults))
            ->withArgs(fn ($domain, $type, $message) => $type === 'dns_changed' && $message === 'DNS records changed: added A 2.2.2.2')
            ->andReturn(...$sendResults);
    $mock->shouldReceive('isConfigured')->andReturn($configured);

    return $mock;
}

function changedDnsChecker(int $times = 1): DnsCheckerService
{
    $checker = Mockery::mock(DnsCheckerService::class);
    $checker->shouldReceive('check')->times($times)->andReturn(
        ['status' => 'warning', 'value' => 1, 'message' => 'DNS records changed: added A 2.2.2.2', 'raw_data' => ['fingerprint' => ['A 2.2.2.2'], 'changed' => true]],
        ['status' => 'ok', 'value' => 1, 'message' => '1 DNS records found', 'raw_data' => ['fingerprint' => ['A 2.2.2.2'], 'changed' => false]],
    );

    return $checker;
}

it('retries a failed dns_changed delivery only on the channel that failed', function () {
    $checker = changedDnsChecker(2);
    $slack = dnsChannel(SlackNotificationService::class, [false, true]);
    $telegram = dnsChannel(TelegramNotificationService::class, [true]);
    $email = dnsChannel(EmailNotificationService::class, [false], configured: false);

    $job = new RunDnsCheck($this->domain);
    $job->handle($checker, $slack, $telegram, $email);

    expect($this->domain->fresh()->pending_dns_notifications)
        ->toMatchArray(['channels' => ['slack'], 'message' => 'DNS records changed: added A 2.2.2.2']);

    $job->handle($checker, $slack, $telegram, $email);

    expect($this->domain->fresh()->pending_dns_notifications)->toBeNull();
});

it('gives up on a pending dns_changed delivery after the cooldown window', function () {
    config(['heimdall.alert_cooldown_hours' => 24]);
    $this->domain->forceFill(['pending_dns_notifications' => ['message' => 'DNS records changed: added A 2.2.2.2', 'channels' => ['slack'], 'since' => now()->subHours(25)->toIso8601String()]])->save();

    $checker = Mockery::mock(DnsCheckerService::class);
    $checker->shouldReceive('check')->andReturn(['status' => 'ok', 'value' => 1, 'message' => 'ok', 'raw_data' => ['changed' => false]]);

    (new RunDnsCheck($this->domain))->handle(
        $checker,
        dnsChannel(SlackNotificationService::class, []),
        dnsChannel(TelegramNotificationService::class, []),
        dnsChannel(EmailNotificationService::class, []),
    );

    expect($this->domain->fresh()->pending_dns_notifications)->toBeNull();
});
