<?php

namespace App\Services\Certificates;

use App\Enums\CertificateAcmeAttemptStatus;
use App\Enums\CertificateAcmeChallengeType;
use App\Enums\CertificateRequestStatus;
use App\Models\CertificateAcmeAccount;
use App\Models\CertificateAcmeAttempt;
use App\Models\CertificateRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class AcmeOrderService
{
    private const DNS_NAME_PATTERN = '/^(?=.{1,253}$)(?:\*\.)?(?:[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?\.)+[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?$/';

    public function __construct(
        private readonly AcmeHttpClient $client,
    ) {}

    /**
     * Create an ACME order for a pending certificate request.
     *
     * The challenge type is retained as the preferred validation method for
     * the subsequent authorization step. ACME newOrder itself does not accept
     * a challenge type.
     */
    public function create(
        CertificateRequest $request,
        CertificateAcmeChallengeType $challengeType,
    ): CertificateAcmeAttempt {
        if (! config('certificate-management.acme.enabled')) {
            throw new RuntimeException('ACME certificate management is disabled.');
        }

        if ($request->status !== CertificateRequestStatus::Pending) {
            throw new RuntimeException('An ACME order can only be created for a pending certificate request.');
        }

        $identifiers = $this->identifiersFor($request);

        if (
            $challengeType === CertificateAcmeChallengeType::Http01 &&
            collect($identifiers)->contains(fn (string $identifier): bool => str_starts_with($identifier, '*.'))
        ) {
            throw new InvalidArgumentException('Wildcard certificates require the DNS-01 challenge type.');
        }

        $directoryUrl = (string) config('certificate-management.acme.directory');
        $account = CertificateAcmeAccount::query()
            ->where('directory_hash', hash('sha256', $directoryUrl))
            ->where('status', 'registered')
            ->whereNotNull('account_url')
            ->first();

        if (! $account) {
            throw new RuntimeException('A registered ACME account is required before creating an order.');
        }

        $attempt = CertificateAcmeAttempt::query()->create([
            'profile_id' => $request->profile_id,
            'account_id' => $account->account_id,
            'request_id' => $request->request_id,
            'challenge_type' => $challengeType,
            'status' => CertificateAcmeAttemptStatus::PendingChallenge,
            'identifiers' => $identifiers,
        ]);

        try {
            $encryptedKey = Storage::disk('security')->get($account->private_key_path);

            if (! is_string($encryptedKey) || $encryptedKey === '') {
                throw new RuntimeException('The stored ACME account private key is missing.');
            }

            try {
                $privateKeyPem = Crypt::decryptString($encryptedKey);
            } catch (Throwable $exception) {
                throw new RuntimeException(
                    'The stored ACME account private key could not be decrypted.',
                    previous: $exception,
                );
            }

            $directory = $this->client->directory();
            $response = $this->client->signedPost(
                url: $directory['newOrder'],
                payload: [
                    'identifiers' => array_map(
                        fn (string $identifier): array => [
                            'type' => 'dns',
                            'value' => $identifier,
                        ],
                        $identifiers,
                    ),
                ],
                privateKeyPem: $privateKeyPem,
                accountUrl: $account->account_url,
            );

            if ($response->status() !== 201) {
                throw new RuntimeException(
                    'ACME order creation failed with HTTP '.$response->status().'.',
                );
            }

            $orderUrl = $response->header('Location');
            $order = $response->json();
            $authorizationUrls = $order['authorizations'] ?? null;
            $finalizeUrl = $order['finalize'] ?? null;

            if (! $this->isHttpsUrl($orderUrl)) {
                throw new RuntimeException('The ACME server returned an invalid order URL.');
            }

            if (
                ($order['status'] ?? null) !== 'pending' ||
                ! is_array($authorizationUrls) ||
                $authorizationUrls === [] ||
                ! array_is_list($authorizationUrls) ||
                ! is_string($finalizeUrl) ||
                ! $this->isHttpsUrl($finalizeUrl)
            ) {
                throw new RuntimeException('The ACME server returned an incomplete or unusable order.');
            }

            foreach ($authorizationUrls as $authorizationUrl) {
                if (! is_string($authorizationUrl) || ! $this->isHttpsUrl($authorizationUrl)) {
                    throw new RuntimeException('The ACME server returned an invalid authorization URL.');
                }
            }

            $expiresAt = null;

            if (isset($order['expires'])) {
                if (! is_string($order['expires'])) {
                    throw new RuntimeException('The ACME server returned an invalid order expiration.');
                }

                try {
                    $expiresAt = Carbon::parse($order['expires']);
                } catch (Throwable $exception) {
                    throw new RuntimeException('The ACME server returned an invalid order expiration.', previous: $exception);
                }
            }

            $attempt->forceFill([
                'order_url' => $orderUrl,
                'authorization_urls' => array_values($authorizationUrls),
                'finalize_url' => $finalizeUrl,
                'expires_at' => $expiresAt,
            ])->save();

            return $attempt->refresh();
        } catch (Throwable $exception) {
            $attempt->forceFill([
                'status' => CertificateAcmeAttemptStatus::Failed,
                'failure_code' => 'order_creation_failed',
                'failure_message' => $exception->getMessage(),
                'completed_at' => now(),
            ])->save();

            throw $exception;
        }
    }

    /**
     * @return array<int, string>
     */
    private function identifiersFor(CertificateRequest $request): array
    {
        $names = array_merge(
            [$request->common_name],
            is_array($request->sans) ? $request->sans : [],
        );

        $identifiers = [];

        foreach ($names as $name) {
            if (
                ! is_string($name) ||
                ! preg_match(self::DNS_NAME_PATTERN, $name) ||
                filter_var($name, FILTER_VALIDATE_IP)
            ) {
                throw new InvalidArgumentException('The certificate request contains an invalid DNS identifier.');
            }

            $normalized = strtolower($name);

            if (str_starts_with($normalized, '*.') && substr_count($normalized, '*') !== 1) {
                throw new InvalidArgumentException('The certificate request contains an invalid wildcard identifier.');
            }

            $identifiers[] = $normalized;
        }

        $identifiers = array_values(array_unique($identifiers));

        if ($identifiers === [] || count($identifiers) > 100) {
            throw new InvalidArgumentException('An ACME order must contain between one and 100 DNS identifiers.');
        }

        return $identifiers;
    }

    private function isHttpsUrl(mixed $url): bool
    {
        return is_string($url)
            && filter_var($url, FILTER_VALIDATE_URL) !== false
            && parse_url($url, PHP_URL_SCHEME) === 'https';
    }
}
