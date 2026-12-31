<?php

use Illuminate\Support\Facades\Http;
use Orchestra\Testbench\Factories\UserFactory;
use PeterSowah\Heimdall\Models\AlertLog;
use PeterSowah\Heimdall\Models\Domain;
use PeterSowah\Heimdall\Models\NotificationSetting;
use PeterSowah\Heimdall\Services\Notifications\SlackNotificationService;

beforeEach(function () {
    Http::fake(['hooks.slack.com/*' => Http::response('ok')]);
    $user = UserFactory::new()->create();
    $this->domain = Domain::create(['user_id' => $user->id, 'name' => 'example.com']);
    NotificationSetting::create(['user_id' => $user->id, 'slack_webhook_url' => 'https://hooks.slack.com/services/x']);
});

it('suppresses repeat expiry warnings within the cooldown', function () {
    $slack = new SlackNotificationService;

    expect($slack->send($this->domain, 'ssl_warning', 'expires soon'))->toBeTrue()
        ->and($slack->send($this->domain, 'ssl_warning', 'expires soon'))->toBeFalse();
});

it('always sends state-change alerts', function (string $type) {
    $slack = new SlackNotificationService;

    expect($slack->send($this->domain, $type, 'first'))->toBeTrue()
        ->and($slack->send($this->domain, $type, 'second'))->toBeTrue()
        ->and(AlertLog::where('alert_type', $type)->count())->toBe(2);
})->with(['uptime_critical', 'uptime_resolved', 'dns_changed']);
