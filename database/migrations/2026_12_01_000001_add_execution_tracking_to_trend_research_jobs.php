<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('trend_research_jobs', function (Blueprint $table) {
            $table->unsignedSmallInteger('attempts')->default(0)->after('result_state');
            $table->timestamp('last_heartbeat_at')->nullable()->after('started_at');
            $table->timestamp('lease_expires_at')->nullable()->after('last_heartbeat_at');
            $table->unsignedInteger('discovered_topic_count')->default(0)->after('result_meta');
            $table->json('provider_summary')->nullable()->after('discovered_topic_count');

            $table->index(['status', 'lease_expires_at']);
        });
    }

    public function down(): void
    {
        Schema::table('trend_research_jobs', function (Blueprint $table) {
            $table->dropIndex(['status', 'lease_expires_at']);
            $table->dropColumn([
                'attempts',
                'last_heartbeat_at',
                'lease_expires_at',
                'discovered_topic_count',
                'provider_summary',
            ]);
        });
    }
};
