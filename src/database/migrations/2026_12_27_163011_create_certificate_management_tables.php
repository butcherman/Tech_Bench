<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('certificate_profiles', function (Blueprint $table) {
            $table->id('profile_id');
            $table->string('identifier', 100)->unique();
            $table->string('name', 120);
            $table->string('consumer', 80);
            $table->text('description')->nullable();
            $table->boolean('renewal_enabled')->default(false);
            $table->timestamps();
        });

        Schema::create('certificates', function (Blueprint $table) {
            $table->id('certificate_id');
            $table->foreignId('profile_id')
                ->constrained('certificate_profiles', 'profile_id')
                ->restrictOnDelete();
            $table->string('source', 32);
            $table->string('status', 32)->default('pending');
            $table->string('common_name', 253);
            $table->json('subject')->nullable();
            $table->json('sans')->nullable();
            $table->string('issuer')->nullable();
            $table->string('serial_number', 255)->nullable();
            $table->string('fingerprint', 128)->nullable();
            $table->string('signature_algorithm', 80)->nullable();
            $table->timestamp('not_before')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->string('certificate_path');
            $table->string('chain_path')->nullable();
            $table->string('private_key_path');
            $table->timestamp('issued_at')->nullable();
            $table->timestamp('installed_at')->nullable();
            $table->timestamp('activated_at')->nullable();
            $table->timestamp('deactivated_at')->nullable();
            $table->timestamps();

            $table->index(['profile_id', 'status']);
            $table->index(['profile_id', 'expires_at']);
        });

        Schema::create('certificate_requests', function (Blueprint $table) {
            $table->id('request_id');
            $table->foreignId('profile_id')
                ->constrained('certificate_profiles', 'profile_id')
                ->restrictOnDelete();
            $table->string('status', 32)->default('pending');
            $table->string('key_algorithm', 16);
            $table->unsignedSmallInteger('key_size')->nullable();
            $table->string('curve', 32)->nullable();
            $table->string('common_name', 253);
            $table->json('subject');
            $table->json('sans');
            $table->string('csr_path');
            $table->string('private_key_path');
            $table->timestamp('requested_at');
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->foreignId('renewal_of_certificate_id')
                ->nullable()
                ->constrained('certificates', 'certificate_id')
                ->restrictOnDelete();

            $table->index(['profile_id', 'status']);
            $table->index(
                ['renewal_of_certificate_id', 'status'],
                'certificate_requests_renewal_status_index'
            );
        });

        Schema::create('certificate_events', function (Blueprint $table) {
            $table->id('event_id');
            $table->foreignId('profile_id')
                ->constrained('certificate_profiles', 'profile_id')
                ->restrictOnDelete();
            $table->foreignId('certificate_id')
                ->nullable()
                ->constrained('certificates', 'certificate_id')
                ->nullOnDelete();
            $table->foreignId('request_id')
                ->nullable()
                ->constrained('certificate_requests', 'request_id')
                ->nullOnDelete();
            $table->string('event_type', 80);
            $table->string('status', 32)->nullable();
            $table->text('message')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('notification_dispatched_at')->nullable();
            $table->timestamp('notification_failed_at')->nullable();
            $table->timestamp('notification_dispatching_at')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['profile_id', 'created_at']);
            $table->index(
                ['event_type', 'notification_dispatched_at'],
                'certificate_events_pending_notifications_index'
            );
            $table->index(
                [
                    'event_type',
                    'notification_dispatched_at',
                    'notification_failed_at',
                ],
                'certificate_events_notification_recovery_index',
            );
            $table->index(
                [
                    'event_type',
                    'notification_dispatched_at',
                    'notification_failed_at',
                    'notification_dispatching_at',
                ],
                'certificate_events_notification_claim_index',
            );
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('certificate_events');
        Schema::dropIfExists('certificate_requests');
        Schema::dropIfExists('certificates');
        Schema::dropIfExists('certificate_profiles');
    }
};
