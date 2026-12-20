<?php

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Support\\Facades\\DB;

return new class extends Migration
{
    public function up(): void
    {
        $acmeCertificateIds = DB::table('certificate_events')
            ->select('certificate_id')
            ->where('event_type', 'certificate_request.fulfilled')
            ->where('status', 'success')
            ->whereNotNull('certificate_id')
            ->whereNotNull('metadata->acme_attempt_id');

        DB::table('certificates')
            ->where('source', 'csr')
            ->whereIn('certificate_id', $acmeCertificateIds)
            ->update(['source' => 'lets_encrypt']);
    }

    public function down(): void
    {
        $acmeCertificateIds = DB::table('certificate_events')
            ->select('certificate_id')
            ->where('event_type', 'certificate_request.fulfilled')
            ->where('status', 'success')
            ->whereNotNull('certificate_id')
            ->whereNotNull('metadata->acme_attempt_id');

        DB::table('certificates')
            ->where('source', 'lets_encrypt')
            ->whereIn('certificate_id', $acmeCertificateIds)
            ->update(['source' => 'csr']);
    }
};
