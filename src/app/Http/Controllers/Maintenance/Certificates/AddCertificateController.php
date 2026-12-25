<?php

namespace App\Http\Controllers\Maintenance\Certificates;

use App\Http\Controllers\Controller;
use App\Models\CertificateAcmeAccount;
use App\Services\Certificates\CertificateService;
use Illuminate\Http\Request;
use Inertia\Inertia;

class AddCertificateController extends Controller
{
    public function __construct(protected CertificateService $svc) {}

    /**
     * Handle the incoming request.
     */
    public function __invoke(Request $request)
    {
        $directoryUrl = (string) config('certificate-management.acme.directory');
        $acmeAccount = CertificateAcmeAccount::query()
            ->where('directory_hash', hash('sha256', $directoryUrl))
            ->first();

        return Inertia::render('Maintenance/Certificates/Create', [
            'profile' => $this->svc->getDefaultProfile(),
            'defaultHostname' => parse_url((string) config('app.url'), PHP_URL_HOST) ?: '',
            'acmeAccount' => $acmeAccount ? [
                'status' => $acmeAccount->status,
                'contactEmail' => $acmeAccount->contact_email,
                'registeredAtLabel' => $acmeAccount->registered_at?->format('M j, Y g:i A'),
            ] : null,
        ]);
    }
}
