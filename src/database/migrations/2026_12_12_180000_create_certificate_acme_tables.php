<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('certificate_acme_accounts', function (Blueprint $table) {
            $table->id('account_id');
            $table->string('directory_url', 2048);
            $table->char('directory_hash', 64)->unique();
            $table->text('account_url')->nullable();
            $table->string('contact_email', 254);
            $table->string('private_key_path', 512);
            $table->string('status', 32)->default('pending');
            $table->timestamp('registered_at')->nullable();
            $table->timestamps();
        });

        Schema::create('certificate_acme_attempts', function (Blueprint $table) {
            $table->id('attempt_id');
            $table->foreignId('profile_id')
                ->constrained('certificate_profiles', 'profile_id')
                ->restrictOnDelete();
            $table->foreignId('account_id')
                ->constrained('certificate_acme_accounts', 'account_id')
                ->restrictOnDelete();
            $table->foreignId('request_id')
                ->constrained('certificate_requests', 'request_id')
                ->restrictOnDelete();
            $table->string('challenge_type', 16);
            $table->string('status', 32)->default('pending_challenge');
            $table->json('identifiers');
            $table->text('order_url')->nullable();
            $table->json('authorization_urls')->nullable();
            $table->json('challenges')->nullable();
            $table->text('finalize_url')->nullable();
            $table->string('challenge_token', 255)->nullable();
            $table->text('challenge_value')->nullable();
            $table->string('challenge_path', 512)->nullable();
            $table->string('failure_code', 100)->nullable();
            $table->text('failure_message')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['profile_id', 'status']);
            $table->index(['account_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('certificate_acme_attempts');
        Schema::dropIfExists('certificate_acme_accounts');
    }
};
