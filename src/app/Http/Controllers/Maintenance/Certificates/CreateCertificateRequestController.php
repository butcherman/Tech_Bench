<?php

namespace App\Http\Controllers\Maintenance\Certificates;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\CreateCertificateRequest;
use App\Models\CertificateProfile;
use App\Services\Certificates\CertificateCsrService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class CreateCertificateRequestController extends Controller
{
    public function __invoke(
        CreateCertificateRequest $request,
        CertificateCsrService $service
    ): RedirectResponse {
        $profile = CertificateProfile::query()
            ->where('identifier', 'tech-bench-web')
            ->firstOrFail();

        $data = $request->validated();
        $hostname = parse_url((string) config('app.url'), PHP_URL_HOST);

        if (! is_string($hostname) || ! $this->sansCoverHostname($data['sans'], $hostname)) {
            throw ValidationException::withMessages([
                'sans' => 'At least one Subject Alternative Name must cover the configured Tech Bench hostname.',
            ])->errorBag('csr_error');
        }

        $subject = array_filter([
            'organizationName' => $data['organization'] ?? null,
            'organizationalUnitName' => $data['organizational_unit'] ?? null,
            'countryName' => isset($data['country']) ? strtoupper($data['country']) : null,
            'stateOrProvinceName' => $data['state'] ?? null,
            'localityName' => $data['locality'] ?? null,
            'emailAddress' => $data['email'] ?? null,
        ], fn ($value) => $value !== null && $value !== '');

        try {
            $certificateRequest = $service->create($profile, [
                'common_name' => $data['common_name'],
                'sans' => $data['sans'],
                'subject' => $subject,
                'key_algorithm' => $data['key_algorithm'],
                'key_size' => $data['key_size'] ?? 2048,
            ]);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages([
                'common_name' => $exception->getMessage(),
            ])->errorBag('csr_error');
        }

        return redirect()
            ->route('admin.certificates.index')
            ->with('success', 'The certificate signing request was generated. Download the CSR and submit it to your certificate authority.')
            ->with('created_csr_id', $certificateRequest->request_id);
    }

    private function sansCoverHostname(array $sans, string $hostname): bool
    {
        foreach ($sans as $name) {
            if (strcasecmp($name, $hostname) === 0) {
                return true;
            }

            if (str_starts_with($name, '*.')) {
                $pattern = '/^[^.]+\\.'.preg_quote(substr($name, 2), '/').'$/i';

                if (preg_match($pattern, $hostname)) {
                    return true;
                }
            }
        }

        return false;
    }
}
