<?php

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('heimdall_notification_settings', function (Blueprint $table) {
            $table->text('slack_webhook_url')->nullable()->change();
            $table->text('telegram_bot_token')->nullable()->change();
        });

        DB::table('heimdall_notification_settings')->orderBy('id')->each(function ($row) {
            $updates = [];

            foreach (['slack_webhook_url', 'telegram_bot_token'] as $column) {
                if ($row->{$column} !== null && ! $this->isEncrypted($row->{$column})) {
                    $updates[$column] = Crypt::encryptString($row->{$column});
                }
            }

            if ($updates !== []) {
                DB::table('heimdall_notification_settings')->where('id', $row->id)->update($updates);
            }
        });
    }

    public function down(): void
    {
        DB::table('heimdall_notification_settings')->orderBy('id')->each(function ($row) {
            $updates = [];

            foreach (['slack_webhook_url', 'telegram_bot_token'] as $column) {
                if ($row->{$column} !== null && $this->isEncrypted($row->{$column})) {
                    $updates[$column] = Crypt::decryptString($row->{$column});
                }
            }

            if ($updates !== []) {
                DB::table('heimdall_notification_settings')->where('id', $row->id)->update($updates);
            }
        });
    }

    private function isEncrypted(string $value): bool
    {
        try {
            Crypt::decryptString($value);

            return true;
        } catch (DecryptException) {
            return false;
        }
    }
};
