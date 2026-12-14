<?php

namespace App\\Console\\Commands\\Maint;

use App\\Services\\Certificates\\CertificateRenewalAcmeStarter;
use Illuminate\\Console\\Command;

class StartCertificateRenewalsCommand extends Command
{
    protected $signature = 'certificates:start-renewals';

    protected $description = 'Start ACME orders for pending certificate renewal requests';

    public function handle(CertificateRenewalAcmeStarter $starter): int
    {
        $results = $starter->start();

        $this->info("Started {$results['started']} ACME renewal order(s).");
        $this->info("Skipped {$results['skipped']} request(s) that were disabled or already had an ACME attempt.");
        $this->info("Failed {$results['failed']} renewal order(s).");

        return $results['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
