<?php

namespace App\Console\Commands\Maint;

use App\Services\Certificates\CertificateExpirationMonitor;
use Illuminate\Console\Command;

class CheckCertificateExpirationCommand extends Command
{
    protected $signature = 'certificates:check-expiration';

    protected $description = 'Check active certificates for upcoming expiration and mark expired certificates';

    public function handle(CertificateExpirationMonitor $monitor): int
    {
        $results = $monitor->check();

        $this->info("Recorded {$results['warnings']} expiration warning(s).");
        $this->info("Marked {$results['expired']} certificate(s) as expired.");

        return self::SUCCESS;
    }
}
