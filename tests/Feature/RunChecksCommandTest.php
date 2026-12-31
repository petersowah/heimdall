<?php

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Queue;
use Orchestra\Testbench\Factories\UserFactory;
use PeterSowah\Heimdall\Jobs\RunDnsCheck;
use PeterSowah\Heimdall\Jobs\RunSslCheck;
use PeterSowah\Heimdall\Jobs\RunUptimeCheck;
use PeterSowah\Heimdall\Jobs\RunWhoisCheck;
use PeterSowah\Heimdall\Models\Domain;

beforeEach(function () {
    Queue::fake();
    $this->user = UserFactory::new()->create();
});

function heimdallDomain(array $attributes = []): Domain
{
    return Domain::forceCreate(array_merge([
        'user_id' => test()->user->id,
        'name' => 'example.com',
        'is_active' => true,
        'check_interval_minutes' => 5,
    ], $attributes));
}

it('checks a domain that has never been checked', function () {
    $domain = heimdallDomain();

    $this->artisan('heimdall:check')->assertSuccessful();

    Queue::assertPushed(RunUptimeCheck::class, 1);
    Queue::assertPushed(RunDnsCheck::class, 1);
    Queue::assertPushed(RunSslCheck::class, 1);
    Queue::assertPushed(RunWhoisCheck::class, 1);

    expect($domain->fresh()->last_checked_at)->not->toBeNull()
        ->and($domain->fresh()->last_expiry_checked_at)->not->toBeNull();
});

it('waits for the domain interval before checking again', function () {
    heimdallDomain([
        'last_checked_at' => now()->subMinutes(2),
        'last_expiry_checked_at' => now()->subMinutes(2),
    ]);

    $this->artisan('heimdall:check')->assertSuccessful();

    Queue::assertNothingPushed();
});

it('runs uptime and dns checks once the interval has passed', function () {
    heimdallDomain([
        'last_checked_at' => now()->subMinutes(5),
        'last_expiry_checked_at' => now()->subHour(),
    ]);

    $this->artisan('heimdall:check')->assertSuccessful();

    Queue::assertPushed(RunUptimeCheck::class, 1);
    Queue::assertPushed(RunDnsCheck::class, 1);
    Queue::assertNotPushed(RunSslCheck::class);
    Queue::assertNotPushed(RunWhoisCheck::class);
});

it('runs ssl and whois checks on the expiry cadence', function () {
    config(['heimdall.expiry_check_hours' => 6]);

    heimdallDomain([
        'last_checked_at' => now(),
        'last_expiry_checked_at' => now()->subHours(6),
    ]);

    $this->artisan('heimdall:check')->assertSuccessful();

    Queue::assertPushed(RunSslCheck::class, 1);
    Queue::assertPushed(RunWhoisCheck::class, 1);
    Queue::assertNotPushed(RunUptimeCheck::class);
});

it('skips inactive domains', function () {
    heimdallDomain(['is_active' => false]);

    $this->artisan('heimdall:check')->assertSuccessful();

    Queue::assertNothingPushed();
});

it('checks everything with --force', function () {
    heimdallDomain(['last_checked_at' => now(), 'last_expiry_checked_at' => now()]);

    $this->artisan('heimdall:check --force')->assertSuccessful();

    Queue::assertPushed(RunUptimeCheck::class, 1);
    Queue::assertPushed(RunSslCheck::class, 1);
});

it('registers itself with the scheduler', function () {
    $events = collect(app(Schedule::class)->events())
        ->filter(fn ($event) => str_contains($event->command ?? '', 'heimdall:check'));

    expect($events)->toHaveCount(1)
        ->and($events->first()->expression)->toBe('* * * * *');
});

it('does not skip one minute domains checked slightly less than a minute ago', function () {
    heimdallDomain([
        'check_interval_minutes' => 1,
        'last_checked_at' => now()->subSeconds(58),
        'last_expiry_checked_at' => now()->subHour(),
    ]);

    $this->artisan('heimdall:check')->assertSuccessful();

    Queue::assertPushed(RunUptimeCheck::class, 1);
});
