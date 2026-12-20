<?php

namespace App\Http\Controllers\Maintenance\Certificates;

use App\Enums\CertificateSource;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ImportCertificateRequest;
use App\Models\CertificateProfile;
use App\Services\Certificates\CertificateImportService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class ImportCertificateController extends Controller
{
    public function __invoke(
        ImportCertificateRequest $request,
        CertificateImportService $service
    ): RedirectResponse {
        $profile = CertificateProfile::query()
            ->where('identifier', 'tech-bench-web')
            ->firstOrFail();

        $hostname = parse_url((string) config('app.url'), PHP_URL_HOST);

        if (! is_string($hostname) || $hostname === '') {
            throw ValidationException::withMessages([
                'certificate' => 'The configured Tech Bench application URL does not contain a valid hostname.',
            ])->errorBag('form_error');
        }

        $data = $request->validated();

        try {
            $service->importManual(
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

        return redirect()
            ->route('admin.certificates.index')
            ->with('success', 'The certificate was imported and passed validation. It has not been installed.');
    }
}
