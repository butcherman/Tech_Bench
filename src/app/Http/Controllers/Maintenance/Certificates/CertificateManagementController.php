<?php

namespace App\Http\Controllers\Maintenance\Certificates;

use App\Http\Controllers\Controller;
use App\Services\Maintenance\CertificateManagmentService;
use Illuminate\Http\Request;
use Inertia\Inertia;

class CertificateManagementController extends Controller
{
    public function __construct(protected CertificateManagmentService $svc) {}

    /**
     * Handle the incoming request.
     */
    public function __invoke(Request $request)
    {
        return Inertia::render('Maintenance/Certificates/Index', [
            // 'profile' => $this->svc->getDefaultProfile(),
            'active-certificate' => $this->svc
                ->getActiveCertificate($this->svc->getDefaultProfile()),
        ]);
    }
}
