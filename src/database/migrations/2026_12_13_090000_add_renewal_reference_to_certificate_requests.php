<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('certificate_requests', function (Blueprint $table) {
            $table->foreignId('renewal_of_certificate_id')
                ->nullable()
                ->after('profile_id')
                ->constrained('certificates', 'certificate_id')
                ->restrictOnDelete();

            $table->index(['renewal_of_certificate_id', 'status'], 'certificate_requests_renewal_status_index');
        });
    }

    public function down(): void
    {
        Schema::table('certificate_requests', function (Blueprint $table) {
            $table->dropIndex('certificate_requests_renewal_status_index');
            $table->dropConstrainedForeignId('renewal_of_certificate_id');
        });
    }
};
