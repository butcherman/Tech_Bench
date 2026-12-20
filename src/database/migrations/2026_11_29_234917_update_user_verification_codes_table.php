<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_verification_codes', function (Blueprint $table) {
            $table->timestamp('expires_at')->nullable()->after('code');
            $table->unsignedTinyInteger('attempts')
                ->default(0)
                ->after('expires_at');

            $table->unique('user_id');
        });
    }

    public function down(): void
    {
        Schema::table('user_verification_codes', function (Blueprint $table) {
            $table->dropUnique(['user_id']);
            $table->dropColumn(['expires_at', 'attempts']);
        });
    }
};
