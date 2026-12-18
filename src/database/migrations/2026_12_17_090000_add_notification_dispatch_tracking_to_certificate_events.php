<?php

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Database\\Schema\\Blueprint;
use Illuminate\\Support\\Facades\\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('certificate_events', function (Blueprint $table) {
            $table->timestamp('notification_dispatched_at')->nullable()->after('metadata');
            $table->index(['event_type', 'notification_dispatched_at'], 'certificate_events_pending_notifications_index');
        });
    }

    public function down(): void
    {
        Schema::table('certificate_events', function (Blueprint $table) {
            $table->dropIndex('certificate_events_pending_notifications_index');
            $table->dropColumn('notification_dispatched_at');
        });
    }
};
