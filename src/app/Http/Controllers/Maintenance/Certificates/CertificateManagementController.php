<?php

namespace App\Http\Controllers\Maintenance\Certificates;

use App\Http\Controllers\Controller;
use App\Services\Certificates\CertificateManagmentService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class CertificateManagementController extends Controller
{
    public function __construct(protected CertificateManagmentService $svc) {}

    /**
     * Handle the incoming request.
     */
    public function __invoke(): Response
    {
        $profile = $this->svc->getDefaultProfile();

        return Inertia::render('Maintenance/Certificates/Index', [
            'active-certificate' => $this->svc
                ->getActiveCertificate($profile),
        ]);
    }
}
