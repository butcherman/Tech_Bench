<?php

namespace App\Http\Controllers\Maintenance\Certificates;

use App\Http\Controllers\Controller;
use App\Services\Certificates\CertificateService;
use Illuminate\Http\Request;
use Inertia\Inertia;

class AddCertificateController extends Controller
{
    public function __construct(protected CertificateService $svc) {}

    /**
     * Handle the incoming request.
     */
    public function __invoke()
    {
        $profile = $this->svc->getDefaultProfile();

        return Inertia::render('Maintenance/Certificates/Create', [
            'profile' => $profile,
            'defaultHostname' => parse_url((string) config('app.url'), PHP_URL_HOST) ?: '',
            'acmeAccount' => $this->svc->getAcmeAccount(),
            'acmeEnabled' => (bool) config('certificate-management.acme.enabled'),
            'acmeAttempts' => $this->svc->getAcmeAttempts($profile),
        ]);
    }
}
