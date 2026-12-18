<?php

namespace App\Services\Certificates;

use App\Enums\CertificateAcmeAttemptStatus;
use App\Enums\CertificateAcmeChallengeType;
use App\Models\CertificateAcmeAttempt;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class AcmeChallengeService
{
    public function __construct(
        private readonly AcmeHttpClient $client,
        private readonly AcmeJwsSigner $signer,
    ) {}

    /**
     * Retrieve every authorization and prepare the requested challenge.
     *
     * This method only prepares challenge material. It deliberately does not
     * acknowledge a challenge or ask the ACME server to validate it.
     *
     * @return array<int, array<string, mixed>>
     */
    public function prepare(CertificateAcmeAttempt $attempt): array
    {
        if ($attempt->status !== CertificateAcmeAttemptStatus::PendingChallenge) {
            throw new RuntimeException('Challenges can only be prepared for a pending ACME attempt.');
        }

        if (! is_string($attempt->order_url) || $attempt->order_url === '' ||
            ! is_array($attempt->authorization_urls) || $attempt->authorization_urls === []) {
            throw new RuntimeException('The ACME order does not contain authorization URLs.');
        }

        if ($attempt->expires_at && $attempt->expires_at->isPast()) {
            throw new RuntimeException('The ACME order has expired. Start a new certificate request.');
        }

        $account = $attempt->account;

        if (! $account || $account->status !== 'registered' || ! $account->account_url) {
            throw new RuntimeException('A registered ACME account is required to prepare challenges.');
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

        $thumbprint = $this->accountKeyThumbprint($privateKeyPem);
        $prepared = [];

        try {
            foreach ($attempt->authorization_urls as $authorizationUrl) {
                if (! $this->isHttpsUrl($authorizationUrl)) {
                    throw new RuntimeException('The ACME order contains an invalid authorization URL.');
                }

                $response = $this->client->signedPost(
                    url: $authorizationUrl,
                    payload: null,
                    privateKeyPem: $privateKeyPem,
                    accountUrl: $account->account_url,
                );

                if (! $response->successful()) {
                    throw new RuntimeException('ACME authorization retrieval failed with HTTP '.$response->status().'.');
                }

                $authorization = $response->json();
                $identifier = $authorization['identifier'] ?? null;
                $authorizationStatus = $authorization['status'] ?? null;
                $wildcard = ($authorization['wildcard'] ?? false) === true;

                if (
                    ! is_array($identifier) ||
                    ($identifier['type'] ?? null) !== 'dns' ||
                    ! is_string($identifier['value'] ?? null) ||
                    ! in_array($authorizationStatus, ['pending', 'valid'], true)
                ) {
                    throw new RuntimeException('The ACME server returned an invalid or unusable authorization.');
                }

                $dnsName = strtolower($identifier['value']);
                $requestedName = $wildcard ? '*.'.$dnsName : $dnsName;

                if (! in_array($requestedName, $attempt->identifiers ?? [], true)) {
                    throw new RuntimeException('The ACME authorization does not match an identifier in this certificate request.');
                }

                if ($authorizationStatus === 'valid') {
                    $prepared[] = [
                        'authorization_url' => $authorizationUrl,
                        'identifier' => $dnsName,
                        'wildcard' => $wildcard,
                        'status' => 'valid',
                    ];

                    continue;
                }

                $challenge = $this->selectChallenge(
                    $authorization['challenges'] ?? null,
                    $attempt->challenge_type,
                );

                $token = $challenge['token'];
                $keyAuthorization = $token.'.'.$thumbprint;
                $expiresAt = $this->challengeExpiry($attempt);

                $details = [
                    'authorization_url' => $authorizationUrl,
                    'identifier' => $dnsName,
                    'wildcard' => $wildcard,
                    'status' => $attempt->challenge_type === CertificateAcmeChallengeType::Http01 ? 'ready' : 'pending',
                    'challenge_url' => $challenge['url'],
                    'token' => $token,
                    'key_authorization' => $keyAuthorization,
                    'expires_at' => $expiresAt?->toIso8601String(),
                ];

                if ($attempt->challenge_type === CertificateAcmeChallengeType::Dns01) {
                    $details['record_name'] = '_acme-challenge.'.$dnsName;
                    $details['value'] = $this->signer->base64UrlEncode(hash('sha256', $keyAuthorization, true));
                } else {
                    $details['path'] = '/.well-known/acme-challenge/'.$token;
                    $details['value'] = $keyAuthorization;
                }

                $prepared[] = $details;
            }
        } catch (Throwable $exception) {
            $attempt->forceFill([
                'status' => CertificateAcmeAttemptStatus::Failed,
                'failure_code' => 'authorization_preparation_failed',
                'failure_message' => $exception->getMessage(),
                'completed_at' => now(),
            ])->save();

            throw $exception;
        }

        $pending = array_values(array_filter(
            $prepared,
            fn (array $challenge): bool => in_array($challenge['status'] ?? null, ['pending', 'ready'], true),
        ));
        $first = $pending[0] ?? null;

        $attempt->forceFill([
            'challenges' => $prepared,
            'challenge_token' => $first['token'] ?? null,
            'challenge_value' => $first['value'] ?? null,
            'challenge_path' => $first['path'] ?? null,
        ])->save();

        return $prepared;
    }

    /**
     * @return array{url: string, token: string}
     */
    private function selectChallenge(mixed $challenges, CertificateAcmeChallengeType $type): array
    {
        if (! is_array($challenges)) {
            throw new RuntimeException('The ACME authorization did not contain a challenge list.');
        }

        foreach ($challenges as $challenge) {
            if (
                is_array($challenge) &&
                ($challenge['type'] ?? null) === $type->value &&
                is_string($challenge['url'] ?? null) &&
                $this->isHttpsUrl($challenge['url']) &&
                is_string($challenge['token'] ?? null) &&
                preg_match('/^[A-Za-z0-9_-]+$/', $challenge['token'])
            ) {
                return [
                    'url' => $challenge['url'],
                    'token' => $challenge['token'],
                ];
            }
        }

        throw new RuntimeException('The ACME authorization does not offer the requested challenge type.');
    }

    private function accountKeyThumbprint(string $privateKeyPem): string
    {
        $privateKey = openssl_pkey_get_private($privateKeyPem);
        $details = $privateKey ? openssl_pkey_get_details($privateKey) : false;

        if (! is_array($details) || ($details['type'] ?? null) !== OPENSSL_KEYTYPE_RSA) {
            throw new RuntimeException('The ACME account private key is invalid.');
        }

        $jwk = [
            'e' => $this->signer->base64UrlEncode($details['rsa']['e']),
            'kty' => 'RSA',
            'n' => $this->signer->base64UrlEncode($details['rsa']['n']),
        ];

        $canonicalJwk = json_encode($jwk, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return $this->signer->base64UrlEncode(hash('sha256', $canonicalJwk, true));
    }

    private function challengeExpiry(CertificateAcmeAttempt $attempt): ?Carbon
    {
        $ttl = max(1, (int) config('certificate-management.acme.challenge_ttl_minutes', 15));
        $expiresAt = now()->addMinutes($ttl);

        if ($attempt->expires_at && $attempt->expires_at->lessThan($expiresAt)) {
            return $attempt->expires_at;
        }

        return $expiresAt;
    }

    private function isHttpsUrl(mixed $url): bool
    {
        return is_string($url)
            && filter_var($url, FILTER_VALIDATE_URL) !== false
            && parse_url($url, PHP_URL_SCHEME) === 'https';
    }
}
