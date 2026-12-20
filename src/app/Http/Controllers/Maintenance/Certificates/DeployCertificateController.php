<?php

namespace App\Http\Controllers\Maintenance\Certificates;

use App\Http\Controllers\Controller;
use App\Models\Certificate;
use App\Services\Certificates\CertificateDeploymentService;
use RuntimeException;

class DeployCertificateController extends Controller
{
    public function __invoke(
        Certificate $certificate,
        CertificateDeploymentService $deployment,
    ) {
        $this->authorize('deploy', $certificate);

        try {
            $deployment->deploy($certificate);
        } catch (RuntimeException $exception) {
            return back()->withErrors([
                'certificate' => $exception->getMessage(),
            ]);
        }

        return back()->with('success', 'SSL certificate installed successfully.');
    }
}
