<?php

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Orchestra\Testbench\Factories\UserFactory;
use PeterSowah\Heimdall\Models\NotificationSetting;

beforeEach(function () {
    $this->user = UserFactory::new()->create();
});

it('returns null values when no settings exist', function () {
    $this->actingAs($this->user)
        ->getJson('/heimdall/api/notification-settings')
        ->assertOk()
        ->assertJson([
            'slack_webhook_url' => null,
            'telegram_bot_token' => null,
            'has_slack' => false,
            'has_telegram' => false,
        ]);
});

it('masks telegram token in response', function () {
    NotificationSetting::create([
        'user_id' => $this->user->id,
        'telegram_bot_token' => 'secret-token',
        'telegram_chat_id' => '12345',
    ]);

    $this->actingAs($this->user)
        ->getJson('/heimdall/api/notification-settings')
        ->assertOk()
        ->assertJsonPath('telegram_bot_token', '***')
        ->assertJsonPath('has_telegram', true);
});

it('creates notification settings', function () {
    $this->actingAs($this->user)
        ->putJson('/heimdall/api/notification-settings', [
            'slack_webhook_url' => 'https://hooks.slack.com/services/foo',
            'notification_emails' => ['ops@example.com'],
        ])
        ->assertOk();

    $setting = NotificationSetting::where('user_id', $this->user->id)->firstOrFail();
    expect($setting->slack_webhook_url)->toBe('https://hooks.slack.com/services/foo');

    $raw = DB::table('heimdall_notification_settings')->where('id', $setting->id)->value('slack_webhook_url');
    expect($raw)->not->toBe('https://hooks.slack.com/services/foo')
        ->and(Crypt::decryptString($raw))->toBe('https://hooks.slack.com/services/foo');
});

it('updates existing notification settings', function () {
    NotificationSetting::create([
        'user_id' => $this->user->id,
        'slack_webhook_url' => 'https://hooks.slack.com/old',
    ]);

    $this->actingAs($this->user)
        ->putJson('/heimdall/api/notification-settings', [
            'slack_webhook_url' => 'https://hooks.slack.com/new',
        ])
        ->assertOk();

    $this->assertDatabaseCount('heimdall_notification_settings', 1);
    expect(NotificationSetting::first()->slack_webhook_url)->toBe('https://hooks.slack.com/new');
});

it('keeps the saved telegram token when the form leaves it blank', function () {
    NotificationSetting::create([
        'user_id' => $this->user->id,
        'telegram_bot_token' => '123456:abc-DEF_ghi',
        'telegram_chat_id' => '12345',
    ]);

    $this->actingAs($this->user)
        ->putJson('/heimdall/api/notification-settings', [
            'telegram_bot_token' => null,
            'telegram_chat_id' => '67890',
        ])
        ->assertOk();

    $setting = NotificationSetting::first();
    expect($setting->telegram_bot_token)->toBe('123456:abc-DEF_ghi')
        ->and($setting->telegram_chat_id)->toBe('67890');
});

it('rejects slack webhooks that are not on hooks.slack.com', function () {
    $this->actingAs($this->user)
        ->putJson('/heimdall/api/notification-settings', [
            'slack_webhook_url' => 'http://169.254.169.254/latest/meta-data',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('slack_webhook_url');
});

it('rejects malformed telegram bot tokens', function () {
    $this->actingAs($this->user)
        ->putJson('/heimdall/api/notification-settings', [
            'telegram_bot_token' => 'abc/../../evil',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('telegram_bot_token');
});

it('rejects invalid email in notification_emails', function () {
    $this->actingAs($this->user)
        ->putJson('/heimdall/api/notification-settings', [
            'notification_emails' => ['not-an-email'],
        ])
        ->assertUnprocessable();
});

it('returns 422 when testing slack with no webhook configured', function () {
    $this->actingAs($this->user)
        ->postJson('/heimdall/api/notification-settings/test/slack')
        ->assertUnprocessable();
});

it('sends test slack notification', function () {
    Http::fake(['https://hooks.slack.com/*' => Http::response('ok', 200)]);

    NotificationSetting::create([
        'user_id' => $this->user->id,
        'slack_webhook_url' => 'https://hooks.slack.com/services/test',
    ]);

    $this->actingAs($this->user)
        ->postJson('/heimdall/api/notification-settings/test/slack')
        ->assertOk();
});

it('returns 422 when slack webhook responds with error', function () {
    Http::fake(['https://hooks.slack.com/*' => Http::response('invalid_payload', 400)]);

    NotificationSetting::create([
        'user_id' => $this->user->id,
        'slack_webhook_url' => 'https://hooks.slack.com/services/test',
    ]);

    $this->actingAs($this->user)
        ->postJson('/heimdall/api/notification-settings/test/slack')
        ->assertUnprocessable();
});

it('returns 422 when testing telegram with no config', function () {
    $this->actingAs($this->user)
        ->postJson('/heimdall/api/notification-settings/test/telegram')
        ->assertUnprocessable();
});

it('sends test telegram notification', function () {
    Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true], 200)]);

    NotificationSetting::create([
        'user_id' => $this->user->id,
        'telegram_bot_token' => 'bot-token',
        'telegram_chat_id' => '12345',
    ]);

    $this->actingAs($this->user)
        ->postJson('/heimdall/api/notification-settings/test/telegram')
        ->assertOk();
});
