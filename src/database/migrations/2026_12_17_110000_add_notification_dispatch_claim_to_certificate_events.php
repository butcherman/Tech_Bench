<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('certificate_events', function (Blueprint $table) {
            $table->timestamp('notification_dispatching_at')->nullable()->after('notification_failed_at');
            $table->index(
                ['event_type', 'notification_dispatched_at', 'notification_failed_at', 'notification_dispatching_at'],
                'certificate_events_notification_claim_index',
            );
        });
    }

    public function down(): void
    {
        Schema::table('certificate_events', function (Blueprint $table) {
            $table->dropIndex('certificate_events_notification_claim_index');
            $table->dropColumn('notification_dispatching_at');
        });
    }
};
