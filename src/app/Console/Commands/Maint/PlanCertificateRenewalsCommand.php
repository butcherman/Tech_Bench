<?php

namespace App\Console\Commands\Maint;

use App\Services\Certificates\CertificateRenewalPlanner;
use Illuminate\Console\Command;

class PlanCertificateRenewalsCommand extends Command
{
    protected $signature = 'certificates:plan-renewals';

    protected $description = 'Create renewal certificate signing requests for eligible active certificates';

    public function handle(CertificateRenewalPlanner $planner): int
    {
        $results = $planner->plan();

        $this->info("Created {$results['created']} certificate renewal request(s).");
        $this->info("Skipped {$results['skipped']} certificate(s) that were already handled or no longer eligible.");

        return self::SUCCESS;
    }
}
