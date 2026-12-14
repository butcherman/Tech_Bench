<?php

namespace App\\Console\\Commands\\Maint;

use App\\Services\\Certificates\\CertificateRenewalHttpAcmeProcessor;
use Illuminate\\Console\\Command;

class ProcessHttpCertificateRenewalsCommand extends Command
{
    protected $signature = 'certificates:process-http-renewals';

    protected $description = 'Automatically validate and issue HTTP-01 certificate renewals';

    public function handle(CertificateRenewalHttpAcmeProcessor $processor): int
    {
        $results = $processor->process();

        $this->info("Issued {$results['issued']} HTTP-01 renewal certificate(s).");
        $this->info("Waiting on {$results['waiting']} HTTP-01 renewal attempt(s).");
        $this->info("Failed {$results['failed']} HTTP-01 renewal attempt(s).");

        return $results['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
