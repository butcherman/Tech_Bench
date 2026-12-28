<?php

namespace App\Http\Controllers\Maintenance\Certificates;

use App\Enums\CertificateSource;
use App\Http\Controllers\Controller;
use App\Http\Requests\Maintenance\ImportCertificateRequest;
use App\Services\Certificates\CertificateManagmentService;
use App\Services\Certificates\ImportCertificateService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class ImportCertificateController extends Controller
{
    public function __construct(protected CertificateManagmentService $svc) {}

    /**
     * Handle the incoming request.
     */
    public function __invoke(ImportCertificateRequest $request, ImportCertificateService $import): RedirectResponse
    {
        $profile = $this->svc->getDefaultProfile();
        $hostname = parse_url((string) config('app.url'), PHP_URL_HOST);
        $data = $request->safe()->collect();

        try {
            $import->importManual(
                $profile,
                $hostname,
                $data['certificate'],
                $data['private_key'],
                $data['intermediate_chain'] ?? null,
                $data['trusted_ca_bundle'] ?? null,
                CertificateSource::from($data['source'])
            );
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages([
                'certificate' => $exception->getMessage(),
            ])->errorBag('form_error');
        }

        return back()->with(
            'success',
            'The certificate was imported and passed validation. It has not been installed.'
        );
    }
}
