<?php

namespace App\Console\Commands\Maint;

use App\Services\Certificates\CertificateDeploymentReconciler;
use Illuminate\Console\Command;

class ReconcileCertificateDeploymentsCommand extends Command
{
    protected $signature = 'certificates:reconcile-deployments';

    protected $description = 'Reconcile certificate activation state against the live NGINX certificate';

    public function handle(CertificateDeploymentReconciler $reconciler): int
    {
        $results = $reconciler->reconcile();

        $this->info("Reconciled {$results['reconciled']} certificate deployment(s).");
        $this->info("Pending verification: {$results['pending']} deployment(s).");
        $this->info("Failed reconciliation: {$results['failed']} deployment(s).");

        return $results['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
