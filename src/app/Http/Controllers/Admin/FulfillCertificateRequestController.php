<?php

namespace App\\Http\\Controllers\\Admin;

use App\\Enums\\CertificateRequestStatus;
use App\\Http\\Controllers\\Controller;
use App\\Http\\Requests\\Admin\\FulfillCertificateRequest;
use App\\Models\\CertificateProfile;
use App\\Services\\Certificates\\CertificateImportService;
use Illuminate\\Http\\RedirectResponse;
use Illuminate\\Validation\\ValidationException;
use InvalidArgumentException;
use RuntimeException;

class FulfillCertificateRequestController extends Controller
{
    public function __invoke(
        FulfillCertificateRequest $request,
        int $certificateRequest,
        CertificateImportService $service
    ): RedirectResponse {
        $profile = CertificateProfile::query()
            ->where('identifier', 'tech-bench-web')
            ->firstOrFail();

        $pendingRequest = $profile->requests()
            ->whereKey($certificateRequest)
            ->firstOrFail();

        if ($pendingRequest->status !== CertificateRequestStatus::Pending) {
            throw ValidationException::withMessages([
                'certificate' => 'This certificate signing request has already been completed.',
            ])->errorBag('fulfillment_error');
        }

        $data = $request->validated();

        try {
            $service->fulfillRequest(
                $pendingRequest,
                $data['certificate'],
                $data['intermediate_chain'] ?? null,
                $data['trusted_ca_bundle'] ?? null
            );
        } catch (InvalidArgumentException|RuntimeException $exception) {
            throw ValidationException::withMessages([
                'certificate' => $exception->getMessage(),
            ])->errorBag('fulfillment_error');
        }

        return redirect()
            ->route('admin.certificates.index')
            ->with('success', 'The issued certificate was validated and associated with the CSR. It has not been installed.');
    }
}
