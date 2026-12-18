<?php

namespace App\Services\Certificates;

use App\Enums\CertificateAcmeAttemptStatus;
use App\Enums\CertificateAcmeChallengeType;
use App\Enums\CertificateRequestStatus;
use App\Models\CertificateAcmeAttempt;
use App\Models\CertificateRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class AcmeAuthorizationService
{
    public function __construct(
        private readonly AcmeHttpClient $client,
    ) {}

    /**
     * Acknowledge verified challenges and check authorization status within a
     * bounded, user-triggered request. Pending authorizations remain resumable.
     *
     * @return array{status: string, valid: array<int, string>, pending: array<int, string>}
     */
    public function acknowledgeAndCheck(CertificateAcmeAttempt $attempt): array
    {
        $lock = Cache::lock('certificate-acme-authorize:'.$attempt->attempt_id, 300);

        if (! $lock->get()) {
            $pending = collect($attempt->challenges ?? [])
                ->pluck('identifier')
                ->filter(fn ($identifier) => is_string($identifier))
                ->values()
                ->all();

            return ['status' => 'pending', 'valid' => [], 'pending' => $pending];
        }

        try {
            $attempt->refresh();

            return $this->acknowledgeAndCheckLocked($attempt);
        } finally {
            $lock->release();
        }
    }

    private function acknowledgeAndCheckLocked(CertificateAcmeAttempt $attempt): array
    {
        if ($attempt->status !== CertificateAcmeAttemptStatus::PendingChallenge) {
            throw new RuntimeException('Only pending ACME attempts can be acknowledged.');
        }

        try {
            if ($attempt->expires_at && $attempt->expires_at->isPast()) {
                throw new RuntimeException('The ACME order has expired. Start a new certificate request.');
            }

            $challenges = $attempt->challenges;

            if (! is_array($challenges) || $challenges === []) {
                throw new RuntimeException('The ACME attempt does not contain prepared challenges.');
            }

            $allowedStatuses = $attempt->challenge_type === CertificateAcmeChallengeType::Http01
                ? ['valid', 'ready', 'acknowledged']
                : ['valid', 'verified', 'acknowledged'];

            foreach ($challenges as $challenge) {
                if (! is_array($challenge) || ! in_array($challenge['status'] ?? null, $allowedStatuses, true)) {
                    throw new RuntimeException($attempt->challenge_type === CertificateAcmeChallengeType::Http01
                        ? 'Every HTTP-01 challenge must be ready before it can be acknowledged.'
                        : 'Every DNS-01 challenge must be verified before it can be acknowledged.');
                }
            }

            $account = $attempt->account;

            if (! $account || $account->status !== 'registered' || ! $account->account_url) {
                throw new RuntimeException('A registered ACME account is required to acknowledge challenges.');
            }

            $encryptedKey = Storage::disk('security')->get($account->private_key_path);

            if (! is_string($encryptedKey) || $encryptedKey === '') {
                throw new RuntimeException('The stored ACME account private key is missing.');
            }

            try {
                $privateKeyPem = Crypt::decryptString($encryptedKey);
            } catch (Throwable $exception) {
                throw new RuntimeException('The stored ACME account private key could not be decrypted.', previous: $exception);
            }

            foreach ($challenges as $index => $challenge) {
                if (! in_array($challenge['status'] ?? null, ['ready', 'verified'], true)) {
                    continue;
                }

                $challengeUrl = $challenge['challenge_url'] ?? null;

                if (! $this->isHttpsUrl($challengeUrl)) {
                    throw new RuntimeException('The ACME challenge contains an invalid acknowledgement URL.');
                }

                $response = $this->client->signedPost(
                    url: $challengeUrl,
                    payload: (object) [],
                    privateKeyPem: $privateKeyPem,
                    accountUrl: $account->account_url,
                );

                if (! $response->successful()) {
                    throw new RuntimeException($this->acmeFailureMessage('ACME challenge acknowledgement', $response));
                }

                $challenges[$index]['status'] = 'acknowledged';
                $attempt->forceFill(['challenges' => $challenges])->save();
            }

            $pollAttempts = min(5, max(1, (int) config('certificate-management.acme.authorization_poll_attempts', 3)));
            $delayMilliseconds = min(5000, max(0, (int) config('certificate-management.acme.authorization_poll_delay_ms', 1500)));
            $valid = [];
            $pending = [];

            foreach ($challenges as $index => $challenge) {
                if (($challenge['status'] ?? null) === 'valid') {
                    $valid[] = $challenge['identifier'];
                    continue;
                }

                $authorizationUrl = $challenge['authorization_url'] ?? null;

                if (! $this->isHttpsUrl($authorizationUrl)) {
                    throw new RuntimeException('The ACME challenge contains an invalid authorization URL.');
                }

                $authorizationStatus = null;

                for ($poll = 1; $poll <= $pollAttempts; $poll++) {
                    $response = $this->client->signedPost(
                        url: $authorizationUrl,
                        payload: null,
                        privateKeyPem: $privateKeyPem,
                        accountUrl: $account->account_url,
                    );

                    if (! $response->successful()) {
                        throw new RuntimeException($this->acmeFailureMessage('ACME authorization check', $response));
                    }

                    $authorizationStatus = $response->json('status');

                    if ($authorizationStatus === 'valid') {
                        $challenges[$index]['status'] = 'valid';
                        $attempt->forceFill(['challenges' => $challenges])->save();
                        $valid[] = $challenge['identifier'];
                        break;
                    }

                    if ($authorizationStatus === 'invalid') {
                        throw new RuntimeException('The ACME server rejected authorization for '.$challenge['identifier'].'.');
                    }

                    if ($authorizationStatus !== 'pending') {
                        throw new RuntimeException('The ACME server returned an unknown authorization status.');
                    }

                    if ($poll < $pollAttempts && $delayMilliseconds > 0) {
                        usleep($delayMilliseconds * 1000);
                    }
                }

                if ($authorizationStatus === 'pending') {
                    $pending[] = $challenge['identifier'];
                }
            }

            $allValid = $pending === [] && count($valid) === count($challenges);

            if ($allValid) {
                $attempt->forceFill([
                    'status' => CertificateAcmeAttemptStatus::Processing,
                    'challenges' => $challenges,
                    'failure_code' => null,
                    'failure_message' => null,
                ])->save();
            } else {
                $attempt->forceFill(['challenges' => $challenges])->save();
            }

            return [
                'status' => $allValid ? 'valid' : 'pending',
                'valid' => array_values(array_unique($valid)),
                'pending' => array_values(array_unique($pending)),
            ];
        } catch (Throwable $exception) {
            DB::transaction(function () use ($attempt, $exception): void {
                $lockedAttempt = CertificateAcmeAttempt::query()
                    ->lockForUpdate()
                    ->find($attempt->getKey());

                if (! $lockedAttempt) {
                    return;
                }

                if ($lockedAttempt->status === CertificateAcmeAttemptStatus::PendingChallenge) {
                    $lockedAttempt->forceFill([
                        'status' => CertificateAcmeAttemptStatus::Failed,
                        'failure_code' => 'authorization_validation_failed',
                        'failure_message' => $exception->getMessage(),
                        'completed_at' => now(),
                    ])->save();
                }

                // DNS-01 failures are terminal: the customer must start a new
                // request after correcting the DNS record or authorization.
                // HTTP-01 renewals remain open for the bounded retry policy.
                $request = $lockedAttempt->certificateRequest;

                if (
                    $lockedAttempt->status === CertificateAcmeAttemptStatus::Failed &&
                    $lockedAttempt->challenge_type === CertificateAcmeChallengeType::Dns01 &&
                    $request?->renewal_of_certificate_id !== null
                ) {
                    CertificateRequest::query()
                        ->whereKey($request->request_id)
                        ->where('status', CertificateRequestStatus::Pending->value)
                        ->update([
                            'status' => CertificateRequestStatus::Failed->value,
                            'completed_at' => now(),
                        ]);
                }
            });

            $attempt->refresh();

            throw $exception;
        }
    }


    /**
     * Preserve the ACME problem document so failures include the CA's reason.
     */
    private function acmeFailureMessage(string $operation, Response $response): string
    {
        $problem = $response->json();
        $details = [];

        if (is_array($problem)) {
            if (is_string($problem['type'] ?? null) && $problem['type'] !== '') {
                $details[] = 'type '.$problem['type'];
            }

            if (is_string($problem['detail'] ?? null) && $problem['detail'] !== '') {
                $details[] = $problem['detail'];
            }

            foreach ($problem['subproblems'] ?? [] as $subproblem) {
                if (! is_array($subproblem)) {
                    continue;
                }

                $subproblemDetails = [];

                if (is_array($subproblem['identifier'] ?? null) && is_string($subproblem['identifier']['value'] ?? null)) {
                    $subproblemDetails[] = $subproblem['identifier']['value'];
                }

                if (is_string($subproblem['type'] ?? null) && $subproblem['type'] !== '') {
                    $subproblemDetails[] = 'type '.$subproblem['type'];
                }

                if (is_string($subproblem['detail'] ?? null) && $subproblem['detail'] !== '') {
                    $subproblemDetails[] = $subproblem['detail'];
                }

                if ($subproblemDetails !== []) {
                    $details[] = implode(': ', $subproblemDetails);
                }
            }
        }

        $message = $operation.' failed with HTTP '.$response->status().'.';

        return $details === []
            ? $message
            : $message.' ACME error: '.implode('; ', $details);
    }

    private function isHttpsUrl(mixed $url): bool
    {
        return is_string($url)
            && filter_var($url, FILTER_VALIDATE_URL) !== false
            && parse_url($url, PHP_URL_SCHEME) === 'https';
    }
}
