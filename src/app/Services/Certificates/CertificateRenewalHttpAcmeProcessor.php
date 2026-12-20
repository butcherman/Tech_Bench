<?php

namespace App\Services\Certificates;

use App\Enums\CertificateAcmeAttemptStatus;
use App\Enums\CertificateAcmeChallengeType;
use App\Enums\CertificateStatus;
use App\Models\Certificate;
use App\Models\CertificateAcmeAttempt;
use App\Models\CertificateEvent;
use App\Models\CertificateRequest;
use App\Models\CertificateProfile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class CertificateRenewalHttpAcmeProcessor
{
    public function __construct(
        private readonly AcmeHttpChallengeVerifier $httpVerifier,
        private readonly AcmeAuthorizationService $authorizations,
        private readonly AcmeFinalizationService $finalization,
        private readonly CertificateRenewalFailureNotifier $failureNotifier,
        private readonly CertificateDeploymentService $deployment,
    ) {}

    /**
     * Advance HTTP-01 renewal attempts using bounded ACME polling.
     *
     * @return array{issued: int, waiting: int, failed: int}
     */
    public function process(): array
    {
        $results = ['issued' => 0, 'waiting' => 0, 'failed' => 0];

        // Recover terminal-failure alerts even when there are no active ACME attempts.
        $this->failureNotifier->dispatchPendingNotifications();

        if (! config('certificate-management.acme.enabled')) {
            return $results;
        }

        $profile = CertificateProfile::query()
            ->where('identifier', 'tech-bench-web')
            ->first();

        if (! $profile) {
            return $results;
        }

        $profile->acmeAttempts()
            ->where('challenge_type', CertificateAcmeChallengeType::Http01)
            ->whereIn('status', [
                CertificateAcmeAttemptStatus::PendingChallenge,
                CertificateAcmeAttemptStatus::Processing,
                CertificateAcmeAttemptStatus::Issued,
            ])
            ->whereHas('certificateRequest', fn ($query) => $query->whereNotNull('renewal_of_certificate_id'))
            ->with('certificateRequest')
            ->orderBy('attempt_id')
            ->chunkById(50, function ($attempts) use (&$results): void {
                foreach ($attempts as $attempt) {
                    try {
                        // Finalization commits the attempt as Issued before this
                        // worker records the renewal event. Recover that narrow
                        // crash window from the importer's atomic fulfillment event.
                        if ($attempt->status === CertificateAcmeAttemptStatus::Issued) {
                            $fulfillment = CertificateEvent::query()
                                ->where('request_id', $attempt->request_id)
                                ->where('event_type', 'certificate_request.fulfilled')
                                ->where('status', 'success')
                                ->where('metadata->acme_attempt_id', $attempt->attempt_id)
                                ->first();

                            $issuedCertificate = $fulfillment?->certificate;

                            if (
                                ! $issuedCertificate
                                || $issuedCertificate->profile_id !== $attempt->profile_id
                                || $fulfillment->profile_id !== $attempt->profile_id
                            ) {
                                Log::warning('Issued HTTP-01 renewal attempt has no matching certificate fulfillment event.', [
                                    'attempt_id' => $attempt->attempt_id,
                                    'request_id' => $attempt->request_id,
                                ]);
                                $results['waiting']++;

                                continue;
                            }

                            $deployed = $this->deployRenewalCertificate($attempt->certificateRequest, $issuedCertificate);

                            $this->recordEvent($attempt, 'certificate.renewal_acme_issued', 'issued', [
                                'issued_certificate_id' => $issuedCertificate->certificate_id,
                                'deployed' => $deployed,
                            ]);
                            $results['issued']++;

                            continue;
                        }

                        if ($attempt->status === CertificateAcmeAttemptStatus::PendingChallenge) {
                            if ($attempt->expires_at && $attempt->expires_at->isPast()) {
                                $attempt->forceFill([
                                    'status' => CertificateAcmeAttemptStatus::Failed,
                                    'failure_code' => 'http_challenge_expired',
                                    'failure_message' => 'The HTTP-01 challenge expired before validation.',
                                    'completed_at' => now(),
                                ])->save();

                                $this->recordEvent($attempt, 'certificate.renewal_acme_failed', 'failed');
                                $this->failureNotifier->notifyIfExhausted($attempt->certificateRequest);
                                $results['failed']++;

                                continue;
                            }

                            if (
                                config('certificate-management.acme.http_challenge_preflight_enabled', false) &&
                                ! $this->httpVerifier->verify($attempt)
                            ) {
                                $results['waiting']++;

                                continue;
                            }

                            $authorization = $this->authorizations->acknowledgeAndCheck($attempt->fresh());

                            if ($authorization['status'] !== 'valid') {
                                $results['waiting']++;

                                continue;
                            }

                            $attempt->refresh();
                        }

                        if ($attempt->status !== CertificateAcmeAttemptStatus::Processing) {
                            $results['waiting']++;

                            continue;
                        }

                        $result = $this->finalization->finalize($attempt);

                        if ($result['status'] === 'issued') {
                            $issuedCertificate = $result['certificate'] ?? null;

                            if (! $issuedCertificate instanceof Certificate) {
                                $results['waiting']++;

                                continue;
                            }

                            $deployed = $this->deployRenewalCertificate($attempt->certificateRequest, $issuedCertificate);

                            $this->recordEvent($attempt, 'certificate.renewal_acme_issued', 'issued', [
                                'issued_certificate_id' => $issuedCertificate->certificate_id,
                                'deployed' => $deployed,
                            ]);
                            $results['issued']++;
                        } elseif ($attempt->fresh()->status === CertificateAcmeAttemptStatus::Failed) {
                            $this->recordEvent($attempt, 'certificate.renewal_acme_failed', 'failed', [
                                'failure_message' => $attempt->fresh()->failure_message,
                            ]);
                            $this->failureNotifier->notifyIfExhausted($attempt->certificateRequest);
                            $results['failed']++;
                        } else {
                            $results['waiting']++;
                        }
                    } catch (Throwable $exception) {
                        Log::warning('Unable to advance HTTP-01 certificate renewal.', [
                            'attempt_id' => $attempt->attempt_id,
                            'request_id' => $attempt->request_id,
                            'exception' => $exception,
                        ]);

                        if ($attempt->fresh()->status === CertificateAcmeAttemptStatus::Failed) {
                            $this->recordEvent($attempt, 'certificate.renewal_acme_failed', 'failed', [
                                'failure_message' => $attempt->fresh()->failure_message,
                            ]);
                            $this->failureNotifier->notifyIfExhausted($attempt->certificateRequest);
                            $results['failed']++;
                        } else {
                            $results['waiting']++;
                        }
                    }
                }
            }, 'attempt_id');

        return $results;
    }

    /**
     * Automatically deploy ordinary HTTP-01 renewals. Wildcard certificates
     * remain customer-managed because their DNS-01 validation is manual.
     */
    private function deployRenewalCertificate(CertificateRequest $request, Certificate $certificate): bool
    {
        $names = [$request->common_name, ...($request->sans ?? [])];

        foreach ($names as $name) {
            if (str_starts_with(trim((string) $name), '*.')) {
                return false;
            }
        }

        $certificate->refresh();

        if ($certificate->status === CertificateStatus::Active) {
            return true;
        }

        if ($certificate->status !== CertificateStatus::Valid) {
            return false;
        }

        // A failed install needs administrator intervention. A state-sync
        // failure is handled by the deployment reconciler, not another install.
        $deploymentNeedsIntervention = CertificateEvent::query()
            ->where('certificate_id', $certificate->certificate_id)
            ->whereIn('event_type', [
                'certificate.deployment_failed',
                'certificate.deployment_state_sync_failed',
            ])
            ->exists();

        if ($deploymentNeedsIntervention) {
            return false;
        }

        $deployedCertificate = $this->deployment->deploy($certificate);

        return $deployedCertificate->fresh()->status === CertificateStatus::Active;
    }

    private function recordEvent(
        CertificateAcmeAttempt $attempt,
        string $eventType,
        string $status,
        array $metadata = [],
    ): void {
        $request = $attempt->certificateRequest;

        if (! $request || ! $request->renewal_of_certificate_id) {
            return;
        }

        DB::transaction(function () use ($attempt, $request, $eventType, $status, $metadata): void {
            // Serialize event creation per renewal request and make replayed
            // processor results idempotent for this attempt and event type.
            $lockedRequest = CertificateRequest::query()
                ->lockForUpdate()
                ->find($request->request_id);

            if (! $lockedRequest) {
                return;
            }

            $alreadyRecorded = CertificateEvent::query()
                ->where('request_id', $lockedRequest->request_id)
                ->where('event_type', $eventType)
                ->where('metadata->attempt_id', $attempt->attempt_id)
                ->exists();

            if ($alreadyRecorded) {
                return;
            }

            $lockedRequest->profile->events()->create([
                'certificate_id' => $lockedRequest->renewal_of_certificate_id,
                'request_id' => $lockedRequest->request_id,
                'event_type' => $eventType,
                'status' => $status,
                'message' => $status === 'issued'
                    ? (($metadata['deployed'] ?? false)
                        ? 'The ACME renewal certificate was issued, installed, and activated.'
                        : 'The ACME renewal certificate was issued. Deployment requires administrator action or DNS validation.')
                    : 'The ACME renewal attempt failed.',
                'metadata' => [
                    'attempt_id' => $attempt->attempt_id,
                    'challenge_type' => $attempt->challenge_type->value,
                    ...$metadata,
                ],
            ]);
        });
    }
}
