<?php

namespace App\Services\Certificates;

use App\Enums\CertificateAcmeAttemptStatus;
use App\Models\Certificate;
use App\Models\CertificateAcmeAttempt;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class AcmeFinalizationService
{
    public function __construct(
        private readonly AcmeHttpClient $client,
        private readonly CertificateImportService $importer,
    ) {}

    /**
     * Finalize an authorized order and import its issued certificate.
     *
     * This method is intended to run from an administrator-triggered request.
     * Order polling is deliberately bounded; a pending result can be checked
     * again by invoking this method later.
     *
     * @return array{status: string, certificate: ?Certificate}
     */
    public function finalize(CertificateAcmeAttempt $attempt): array
    {
        // All entry points (manual actions, DNS workflow, and scheduled HTTP
        // renewals) share this lock so an order can only be imported once.
        $lock = Cache::lock('certificate-acme-finalize:'.$attempt->attempt_id, 300);

        if (! $lock->get()) {
            return ['status' => 'pending', 'certificate' => null];
        }

        try {
            // The caller may hold a stale model instance. Re-read state after
            // acquiring the lock before making any ACME or import changes.
            $attempt->refresh();

            if ($attempt->status !== CertificateAcmeAttemptStatus::Processing) {
                throw new RuntimeException('Only authorized ACME attempts can be finalized.');
            }

            return $this->finalizeLocked($attempt);
        } finally {
            $lock->release();
        }
    }

    private function finalizeLocked(CertificateAcmeAttempt $attempt): array
    {
        if ($attempt->status !== CertificateAcmeAttemptStatus::Processing) {
            throw new RuntimeException('Only authorized ACME attempts can be finalized.');
        }

        try {
            $request = $attempt->certificateRequest;

            if (! $request || ! in_array($request->status->value, ['pending', 'fulfilled'], true)) {
                throw new RuntimeException('A pending or previously fulfilled certificate request is required to finalize this ACME order.');
            }

            // Import and fulfillment-event creation are atomic. Recover the
            // exact prior result before expiry checks or network access so a
            // crash after import cannot turn a successful issuance into failure.
            if ($request->status->value === 'fulfilled') {
                $certificate = $this->importer->findCompletedAcmeFulfillment(
                    $request,
                    $attempt->attempt_id
                );

                if ($certificate === null) {
                    throw new RuntimeException('The certificate request was fulfilled by a different ACME attempt or has no matching completion event.');
                }

                $attempt->forceFill([
                    'status' => CertificateAcmeAttemptStatus::Issued,
                    'failure_code' => null,
                    'failure_message' => null,
                    'completed_at' => now(),
                ])->save();

                return ['status' => 'issued', 'certificate' => $certificate];
            }

            if ($attempt->expires_at && $attempt->expires_at->isPast()) {
                throw new RuntimeException('The ACME order has expired. Start a new certificate request.');
            }

            if (! $this->isHttpsUrl($attempt->order_url) || ! $this->isHttpsUrl($attempt->finalize_url)) {
                throw new RuntimeException('The ACME attempt does not contain valid order and finalize URLs.');
            }

            $account = $attempt->account;

            if (! $account || $account->status !== 'registered' || ! $this->isHttpsUrl($account->account_url)) {
                throw new RuntimeException('A registered ACME account is required to finalize this order.');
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

            $csrPem = Storage::disk('security')->get($request->csr_path);

            if (! is_string($csrPem) || trim($csrPem) === '' || openssl_csr_get_subject($csrPem) === false) {
                throw new RuntimeException('The stored certificate signing request is missing or invalid.');
            }

            $csrBody = preg_replace(
                '/-----BEGIN CERTIFICATE REQUEST-----|-----END CERTIFICATE REQUEST-----|\s+/',
                '',
                $csrPem,
            );
            $csrDer = is_string($csrBody) ? base64_decode($csrBody, true) : false;

            if (! is_string($csrDer) || $csrDer === '') {
                throw new RuntimeException('The stored certificate signing request could not be encoded for ACME.');
            }

            $order = $this->getOrder($attempt->order_url, $privateKeyPem, $account->account_url);
            $orderStatus = $order['status'] ?? null;

            if ($orderStatus === 'invalid') {
                throw new RuntimeException('The ACME server marked the certificate order as invalid.');
            }

            if ($orderStatus === 'pending') {
                return ['status' => 'pending', 'certificate' => null];
            }

            if ($orderStatus === 'ready') {
                $response = $this->client->signedPost(
                    url: $attempt->finalize_url,
                    payload: ['csr' => $this->base64UrlEncode($csrDer)],
                    privateKeyPem: $privateKeyPem,
                    accountUrl: $account->account_url,
                );

                if (! $response->successful()) {
                    throw new RuntimeException('ACME order finalization failed with HTTP '.$response->status().'.');
                }
            } elseif ($orderStatus !== 'processing' && $orderStatus !== 'valid') {
                throw new RuntimeException('The ACME server returned an unknown order status.');
            }

            $pollAttempts = min(5, max(1, (int) config('certificate-management.acme.order_poll_attempts', 3)));
            $delayMilliseconds = min(5000, max(0, (int) config('certificate-management.acme.order_poll_delay_ms', 1500)));
            $order = null;

            for ($poll = 1; $poll <= $pollAttempts; $poll++) {
                if ($poll > 1 && $delayMilliseconds > 0) {
                    usleep($delayMilliseconds * 1000);
                }

                $order = $this->getOrder($attempt->order_url, $privateKeyPem, $account->account_url);
                $orderStatus = $order['status'] ?? null;

                if ($orderStatus === 'valid') {
                    break;
                }

                if ($orderStatus === 'invalid') {
                    throw new RuntimeException('The ACME server marked the certificate order as invalid.');
                }

                if ($orderStatus !== 'processing' && $orderStatus !== 'ready') {
                    throw new RuntimeException('The ACME server returned an unexpected order status while issuing the certificate.');
                }
            }

            if (($order['status'] ?? null) !== 'valid') {
                return ['status' => 'pending', 'certificate' => null];
            }

            $certificateUrl = $order['certificate'] ?? null;

            if (! $this->isHttpsUrl($certificateUrl)) {
                throw new RuntimeException('The valid ACME order does not contain a valid certificate URL.');
            }

            $certificateResponse = $this->client->signedPost(
                url: $certificateUrl,
                payload: null,
                privateKeyPem: $privateKeyPem,
                accountUrl: $account->account_url,
            );

            if (! $certificateResponse->successful()) {
                throw new RuntimeException('ACME certificate retrieval failed with HTTP '.$certificateResponse->status().'.');
            }

            $certificatePem = trim($certificateResponse->body());

            if (! str_contains($certificatePem, '-----BEGIN CERTIFICATE-----')) {
                throw new RuntimeException('The ACME server returned an invalid certificate chain.');
            }

            // The importer parses the complete PEM bundle, separating the leaf
            // certificate from its intermediates before validating and storing it.
            $certificate = $this->importer->fulfillRequest($request, $certificatePem, acmeAttemptId: $attempt->attempt_id);

            $attempt->forceFill([
                'status' => CertificateAcmeAttemptStatus::Issued,
                'failure_code' => null,
                'failure_message' => null,
                'completed_at' => now(),
            ])->save();

            return ['status' => 'issued', 'certificate' => $certificate];
        } catch (Throwable $exception) {
            $attempt->forceFill([
                'status' => CertificateAcmeAttemptStatus::Failed,
                'failure_code' => 'order_finalization_failed',
                'failure_message' => $exception->getMessage(),
                'completed_at' => now(),
            ])->save();

            throw $exception;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function getOrder(string $orderUrl, string $privateKeyPem, string $accountUrl): array
    {
        $response = $this->client->signedPost(
            url: $orderUrl,
            payload: null,
            privateKeyPem: $privateKeyPem,
            accountUrl: $accountUrl,
        );

        if (! $response->successful()) {
            throw new RuntimeException('ACME order status check failed with HTTP '.$response->status().'.');
        }

        $order = $response->json();

        if (! is_array($order) || ! is_string($order['status'] ?? null)) {
            throw new RuntimeException('The ACME server returned an invalid order response.');
        }

        return $order;
    }

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function isHttpsUrl(mixed $url): bool
    {
        return is_string($url)
            && filter_var($url, FILTER_VALIDATE_URL) !== false
            && parse_url($url, PHP_URL_SCHEME) === 'https';
    }
}
