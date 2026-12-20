<?php

namespace App\Services\Certificates;

use App\Enums\CertificateRequestStatus;
use App\Enums\CertificateSource;
use App\Enums\CertificateStatus;
use App\Models\Certificate;
use App\Models\CertificateEvent;
use App\Models\CertificateProfile;
use App\Models\CertificateRequest;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class CertificateImportService
{
    public function __construct(
        protected CertificateParser $parser,
        protected CertificateValidator $validator
    ) {}

    /**
     * Import a certificate and its private key supplied by an administrator.
     *
     * The certificate PEM may contain the leaf followed by intermediate
     * certificates. Trusted roots are supplied separately and are never
     * inferred from the uploaded chain.
     */
    public function importManual(
        CertificateProfile $profile,
        string $hostname,
        string $certificatePem,
        string $privateKeyPem,
        ?string $intermediatePem = null,
        ?string $trustedCaBundle = null,
        CertificateSource $source = CertificateSource::Manual
    ): Certificate {
        if (! in_array($source, [CertificateSource::Manual, CertificateSource::InternalCa], true)) {
            throw new InvalidArgumentException('Manual imports must use the manual or internal CA certificate source.');
        }

        return $this->storeValidatedCertificate(
            $profile,
            $hostname,
            $certificatePem,
            $privateKeyPem,
            $intermediatePem,
            $trustedCaBundle,
            $source
        );
    }

    /**
     * Fulfil a pending CSR using the certificate returned by the issuing CA.
     * The private key is loaded from the request's encrypted keystore file;
     * callers never provide or receive that private key.
     */
    public function fulfillRequest(
        CertificateRequest $request,
        string $certificatePem,
        ?string $intermediatePem = null,
        ?string $trustedCaBundle = null,
        ?int $acmeAttemptId = null
    ): Certificate {
        // A replay is safe only for the exact ACME attempt that committed
        // the fulfillment event and certificate in the same transaction.
        if ($acmeAttemptId !== null) {
            $completedCertificate = $this->findCompletedAcmeFulfillment($request, $acmeAttemptId);

            if ($completedCertificate !== null) {
                return $completedCertificate;
            }
        }

        if ($request->status !== CertificateRequestStatus::Pending) {
            throw new InvalidArgumentException('Only pending certificate requests can be fulfilled.');
        }

        $disk = Storage::disk('security');
        $encryptedKey = $disk->get($request->private_key_path);

        if (! is_string($encryptedKey) || $encryptedKey === '') {
            throw new RuntimeException('The private key for this certificate request is missing.');
        }

        try {
            $privateKeyPem = Crypt::decryptString($encryptedKey);
        } catch (Throwable $exception) {
            throw new RuntimeException('The private key for this certificate request could not be decrypted.', previous: $exception);
        }

        return $this->storeValidatedCertificate(
            $request->profile,
            $request->common_name,
            $certificatePem,
            $privateKeyPem,
            $intermediatePem,
            $trustedCaBundle,
            $acmeAttemptId !== null ? CertificateSource::LetsEncrypt : CertificateSource::Csr,
            $request,
            $acmeAttemptId
        );
    }

    /**
     * Find a certificate already imported by this exact ACME attempt.
     *
     * This is intentionally separate from fulfillRequest so finalization can
     * recover before checking order expiry or making another ACME request.
     */
    public function findCompletedAcmeFulfillment(
        CertificateRequest $request,
        int $acmeAttemptId
    ): ?Certificate {
        $completedEvent = CertificateEvent::query()
            ->where('request_id', $request->request_id)
            ->where('event_type', 'certificate_request.fulfilled')
            ->where('status', 'success')
            ->where('metadata->acme_attempt_id', $acmeAttemptId)
            ->first();

        if ($completedEvent === null) {
            return null;
        }

        $certificate = $completedEvent->certificate;

        if (
            ! $certificate
            || $certificate->profile_id !== $request->profile_id
            || $completedEvent->profile_id !== $request->profile_id
        ) {
            throw new RuntimeException('The completed ACME fulfillment event is missing its certificate.');
        }

        return $certificate;
    }

    protected function storeValidatedCertificate(
        CertificateProfile $profile,
        string $hostname,
        string $certificatePem,
        string $privateKeyPem,
        ?string $intermediatePem,
        ?string $trustedCaBundle,
        CertificateSource $source,
        ?CertificateRequest $request = null,
        ?int $acmeAttemptId = null
    ): Certificate {
        $bundlePem = $certificatePem."\n".($intermediatePem ?? '');
        $bundle = $this->parser->parse($bundlePem);
        $validationHostname = str_starts_with($hostname, '*.')
            ? 'certificate-validation.'.substr($hostname, 2)
            : $hostname;

        $result = $this->validator->validate(
            $bundle,
            $validationHostname,
            $privateKeyPem,
            $trustedCaBundle
        );

        if (! $result->isValid()) {
            throw new InvalidArgumentException(
                'The certificate failed validation: '.implode('; ', array_column($result->errors, 'message'))
            );
        }

        if ($request !== null) {
            $this->assertRequestMatchesCertificate($request, $result->metadata);
        }

        $directory = 'certificates/'.$profile->profile_id.'/'.Str::uuid();
        $certificatePath = $directory.'/certificate.crt';
        $chainPath = $bundle['chain_pem'] !== '' ? $directory.'/intermediate.crt' : null;
        $privateKeyPath = $directory.'/private.key.enc';

        $disk = Storage::disk('security');

        try {
            if (! $disk->put($certificatePath, $bundle['leaf_pem'])) {
                throw new RuntimeException('Unable to store the certificate.');
            }

            if ($chainPath !== null && ! $disk->put($chainPath, $bundle['chain_pem'])) {
                throw new RuntimeException('Unable to store the intermediate certificate chain.');
            }

            if (! $disk->put($privateKeyPath, Crypt::encryptString($privateKeyPem))) {
                throw new RuntimeException('Unable to securely store the certificate private key.');
            }

            return DB::transaction(function () use (
                $profile,
                $source,
                $result,
                $certificatePath,
                $chainPath,
                $privateKeyPath,
                $request,
                $acmeAttemptId
            ): Certificate {
                // Multiple ACME attempts can target one request. Lock and
                // re-check the request here so only one can fulfill it.
                $lockedRequest = null;

                if ($request !== null) {
                    $lockedRequest = CertificateRequest::query()
                        ->lockForUpdate()
                        ->find($request->request_id);

                    if (
                        ! $lockedRequest ||
                        $lockedRequest->status !== CertificateRequestStatus::Pending
                    ) {
                        throw new InvalidArgumentException('Only pending certificate requests can be fulfilled.');
                    }

                    if ($lockedRequest->profile_id !== $profile->profile_id) {
                        throw new InvalidArgumentException('The certificate request does not belong to the supplied profile.');
                    }
                }

                $metadata = $result->metadata;

                $certificate = Certificate::create([
                    'profile_id' => $lockedRequest?->profile_id ?? $profile->profile_id,
                    'source' => $source,
                    'status' => CertificateStatus::Valid,
                    'common_name' => $metadata['common_name'] ?? '',
                    'subject' => $metadata['subject'],
                    'sans' => $metadata['sans'],
                    'issuer' => $metadata['issuer']['CN'] ?? json_encode($metadata['issuer']),
                    'serial_number' => $metadata['serial_number'],
                    'fingerprint' => $metadata['fingerprint'],
                    'signature_algorithm' => $metadata['signature_algorithm'],
                    'not_before' => $metadata['not_before'],
                    'expires_at' => $metadata['expires_at'],
                    'certificate_path' => $certificatePath,
                    'chain_path' => $chainPath,
                    'private_key_path' => $privateKeyPath,
                    'issued_at' => $metadata['not_before'],
                ]);

                if ($lockedRequest !== null) {
                    $lockedRequest->update([
                        'status' => CertificateRequestStatus::Fulfilled,
                        'completed_at' => now(),
                    ]);
                }

                ($lockedRequest?->profile ?? $profile)->events()->create([
                    'certificate_id' => $certificate->certificate_id,
                    'request_id' => $lockedRequest?->request_id,
                    'event_type' => $lockedRequest === null ? 'certificate.imported' : 'certificate_request.fulfilled',
                    'status' => 'success',
                    'message' => $lockedRequest === null
                        ? 'A certificate was imported and passed validation.'
                        : 'The issued certificate matched the pending CSR and passed validation.',
                    'metadata' => [
                        'source' => $source->value,
                        'fingerprint' => $metadata['fingerprint'],
                        'expires_at' => $metadata['expires_at'],
                        ...($acmeAttemptId !== null && $lockedRequest !== null
                            ? ['acme_attempt_id' => $acmeAttemptId]
                            : []),
                    ],
                ]);

                return $certificate;
            });
        } catch (Throwable $exception) {
            $disk->deleteDirectory($directory);

            throw $exception;
        }
    }

    protected function assertRequestMatchesCertificate(
        CertificateRequest $request,
        array $metadata
    ): void {
        $expectedNames = array_map('strtolower', $request->sans ?? []);
        $issuedNames = array_map('strtolower', $metadata['sans'] ?? []);

        foreach ($expectedNames as $expectedName) {
            if (! in_array($expectedName, $issuedNames, true)) {
                throw new InvalidArgumentException(
                    "The issued certificate does not contain the requested DNS name {$expectedName}."
                );
            }
        }

        if (
            strtolower($metadata['common_name'] ?? '') !== strtolower($request->common_name)
            && ! in_array(strtolower($request->common_name), $issuedNames, true)
        ) {
            throw new InvalidArgumentException('The issued certificate does not match the common name in the pending CSR.');
        }
    }
}
