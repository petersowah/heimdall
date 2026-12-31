<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('heimdall_domains', function (Blueprint $table) {
            $table->json('pending_dns_notifications')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('heimdall_domains', function (Blueprint $table) {
            $table->dropColumn('pending_dns_notifications');
        });
    }
};
