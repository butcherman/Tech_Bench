<?php

namespace App\Console\Commands\Maint;

use App\Services\Certificates\CertificateRenewalDnsReminder;
use Illuminate\Console\Command;

class RemindDnsCertificateRenewalsCommand extends Command
{
    protected $signature = 'certificates:remind-dns-renewals';

    protected $description = 'Remind administrators about pending manual DNS-01 certificate renewals';

    public function handle(CertificateRenewalDnsReminder $reminders): int
    {
        $results = $reminders->sendDueReminders();

        $this->info("Sent {$results['reminded']} DNS renewal reminder(s).");
        $this->info("Skipped {$results['skipped']} renewal attempt(s) that are not due or no longer pending.");

        return self::SUCCESS;
    }
}
