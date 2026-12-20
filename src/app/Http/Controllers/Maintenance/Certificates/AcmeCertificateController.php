<?php

namespace App\Http\Controllers\Maintenance\Certificates;

use App\Enums\CertificateAcmeChallengeType;
use App\Enums\CertificateRequestStatus;
use App\Http\Controllers\Controller;
use App\Models\AppSettings;
use App\Models\CertificateAcmeAttempt;
use App\Models\CertificateProfile;
use App\Models\CertificateRequest;
use App\Services\Certificates\AcmeAccountService;
use App\Services\Certificates\AcmeAuthorizationService;
use App\Services\Certificates\AcmeChallengeService;
use App\Services\Certificates\AcmeDnsChallengeVerifier;
use App\Services\Certificates\AcmeDnsIssuanceWorkflow;
use App\Services\Certificates\AcmeFinalizationService;
use App\Services\Certificates\AcmeOrderService;
use App\Services\Certificates\CertificateCsrService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;

class AcmeCertificateController extends Controller
{
    public function requestLetsEncrypt(
        Request $request,
        AcmeAccountService $accounts,
        CertificateCsrService $csrs,
        AcmeOrderService $orders,
        AcmeChallengeService $challenges,
    ): RedirectResponse {
        $this->authorize('update', AppSettings::class);

        $data = $request->validate([
            'contact_email' => ['required', 'email', 'max:254'],
        ]);

        $profile = $this->profile();
        $hostname = parse_url((string) config('app.url'), PHP_URL_HOST);

        if (! is_string($hostname) || $hostname === '') {
            throw ValidationException::withMessages([
                'setup' => 'The Tech Bench application URL does not contain a valid public hostname.',
            ])->errorBag('acme_setup_error');
        }

        try {
            $accounts->register($data['contact_email']);

            $certificateRequest = $csrs->create($profile, [
                'common_name' => $hostname,
                'sans' => [$hostname],
                'subject' => [],
                'key_algorithm' => 'rsa',
                'key_size' => 2048,
            ]);

            $attempt = $orders->create($certificateRequest, CertificateAcmeChallengeType::Http01);
            $challenges->prepare($attempt);
        } catch (InvalidArgumentException|RuntimeException $exception) {
            throw ValidationException::withMessages([
                'setup' => $exception->getMessage(),
            ])->errorBag('acme_setup_error');
        }

        return $this->redirectSuccess(
            'The certificate request has started. Tech Bench will serve the HTTP validation response automatically. Ensure public inbound TCP port 80 reaches this server.',
        );
    }

    public function registerAccount(Request $request, AcmeAccountService $service): RedirectResponse
    {
        $this->authorize('update', AppSettings::class);

        $data = $request->validate([
            'contact_email' => ['required', 'email', 'max:254'],
        ]);

        try {
            $service->register($data['contact_email']);
        } catch (InvalidArgumentException|RuntimeException $exception) {
            throw ValidationException::withMessages([
                'contact_email' => $exception->getMessage(),
            ])->errorBag('acme_account_error');
        }

        return $this->redirectSuccess('The ACME account is registered and ready to issue certificates.');
    }

    public function createOrder(
        Request $request,
        int $certificateRequest,
        AcmeOrderService $orders,
        AcmeChallengeService $challenges,
    ): RedirectResponse {
        $this->authorize('update', AppSettings::class);

        $data = $request->validate([
            'challenge_type' => ['required', 'in:dns-01,http-01'],
        ]);

        $pendingRequest = $this->certificateRequest($certificateRequest);

        // The scheduled renewal starter uses this same request-scoped lock.
        // Manual order creation must participate so both entry points cannot
        // create concurrent ACME orders for one renewal request.
        $lock = null;

        if ($pendingRequest->renewal_of_certificate_id !== null) {
            $lock = Cache::lock('certificate-renewal-acme-start:'.$pendingRequest->request_id, 1800);

            if (! $lock->get()) {
                throw ValidationException::withMessages([
                    'acme' => 'An ACME order is already being started for this renewal request. Please try again shortly.',
                ])->errorBag('acme_error');
            }
        }

        try {
            try {
                $attempt = $orders->create(
                    $pendingRequest,
                    CertificateAcmeChallengeType::from($data['challenge_type']),
                );

                $challenges->prepare($attempt);
            } catch (InvalidArgumentException|RuntimeException $exception) {
                throw ValidationException::withMessages([
                    'acme' => $exception->getMessage(),
                ])->errorBag('acme_error');
            }
        } finally {
            $lock?->release();
        }

        return $this->redirectSuccess($attempt->challenge_type === CertificateAcmeChallengeType::Dns01
            ? 'The ACME order was created. Publish the displayed DNS TXT records, then verify them.'
            : 'The ACME order was created. Ensure public inbound TCP port 80 reaches Tech Bench, then ask ACME to validate the HTTP challenge.');
    }

    public function verifyDns(
        Request $request,
        int $attempt,
        AcmeDnsChallengeVerifier $verifier,
    ): RedirectResponse {
        $this->authorize('update', AppSettings::class);

        $acmeAttempt = $this->attempt($attempt);

        try {
            $recordNames = $verifier->verify($acmeAttempt);
        } catch (RuntimeException $exception) {
            throw ValidationException::withMessages([
                'acme' => $exception->getMessage(),
            ])->errorBag('acme_error');
        }

        return $this->redirectSuccess('DNS TXT records verified: '.implode(', ', $recordNames).'. You can now ask the ACME server to validate them.');
    }

    public function acknowledge(
        Request $request,
        int $attempt,
        AcmeAuthorizationService $authorizations,
    ): RedirectResponse {
        $this->authorize('update', AppSettings::class);

        try {
            $result = $authorizations->acknowledgeAndCheck($this->attempt($attempt));
        } catch (RuntimeException $exception) {
            throw ValidationException::withMessages([
                'acme' => $exception->getMessage(),
            ])->errorBag('acme_error');
        }

        if ($result['status'] === 'valid') {
            return $this->redirectSuccess('All ACME authorizations are valid. The order is ready to finalize.');
        }

        return $this->redirectSuccess('The ACME server is still processing authorization. You can check again shortly.');
    }

    public function finalize(
        Request $request,
        int $attempt,
        AcmeFinalizationService $finalization,
    ): RedirectResponse {
        $this->authorize('update', AppSettings::class);

        try {
            $result = $finalization->finalize($this->attempt($attempt));
        } catch (InvalidArgumentException|RuntimeException $exception) {
            throw ValidationException::withMessages([
                'acme' => $exception->getMessage(),
            ])->errorBag('acme_error');
        }

        if ($result['status'] === 'issued') {
            return $this->redirectSuccess('The ACME certificate was issued, validated, and imported. It has not been installed.');
        }

        return $this->redirectSuccess('The ACME order is still processing. You can check for issuance again shortly.');
    }

    public function processAndIssue(
        Request $request,
        int $attempt,
        AcmeDnsIssuanceWorkflow $workflow,
    ): RedirectResponse {
        $this->authorize('update', AppSettings::class);

        $acmeAttempt = $this->attempt($attempt);

        try {
            $result = $workflow->process($acmeAttempt);
        } catch (InvalidArgumentException|RuntimeException $exception) {
            throw ValidationException::withMessages([
                'acme' => $exception->getMessage(),
            ])->errorBag('acme_error');
        }

        return match ($result['status']) {
            'issued' => $this->redirectSuccess('The ACME certificate was issued, validated, and imported. It has not been installed.'),
            'issuance_pending' => $this->redirectSuccess('The ACME order is still processing. Select Check issuance to check again.'),
            default => $this->redirectSuccess('DNS verification is complete. The ACME server is still processing authorization. Select Verify DNS and Issue to check again.'),
        };
    }

    private function certificateRequest(int $id): CertificateRequest
    {
        $profile = $this->profile();

        return $profile->requests()
            ->whereKey($id)
            ->where('status', CertificateRequestStatus::Pending->value)
            ->firstOrFail();
    }

    private function attempt(int $id): CertificateAcmeAttempt
    {
        return $this->profile()->acmeAttempts()->whereKey($id)->firstOrFail();
    }

    private function profile(): CertificateProfile
    {
        return CertificateProfile::query()
            ->where('identifier', 'tech-bench-web')
            ->firstOrFail();
    }

    private function redirectSuccess(string $message): RedirectResponse
    {
        return redirect()->route('admin.certificates.index')->with('success', $message);
    }
}
