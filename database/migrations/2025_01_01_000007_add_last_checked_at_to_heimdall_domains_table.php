<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('heimdall_domains', function (Blueprint $table) {
            $table->timestamp('last_checked_at')->nullable()->index();
            $table->timestamp('last_expiry_checked_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('heimdall_domains', function (Blueprint $table) {
            $table->dropIndex(['last_checked_at']);
            $table->dropColumn(['last_checked_at', 'last_expiry_checked_at']);
        });
    }
};
