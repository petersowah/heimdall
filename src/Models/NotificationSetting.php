<?php

namespace PeterSowah\Heimdall\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NotificationSetting extends Model
{
    protected $table = 'heimdall_notification_settings';

    protected $fillable = [
        'user_id',
        'slack_webhook_url',
        'telegram_bot_token',
        'telegram_chat_id',
        'notification_emails',
    ];

    protected function casts(): array
    {
        return [
            'notification_emails' => 'array',
            'slack_webhook_url' => 'encrypted',
            'telegram_bot_token' => 'encrypted',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(config('auth.providers.users.model', User::class));
    }
}
