<?php

namespace App\Services\Certificates;

use Illuminate\Support\Facades\Http;
use RuntimeException;

class SidecarCertificateClient
{
    private const TARGET = 'tech-bench-web';

    /**
     * Deploy certificate material to the fixed Tech Bench web target.
     *
     * Private-key material is sent only over the internal Docker network and
     * is never included in logs or exception messages.
     *
     * @return array{target: string, status: string, fingerprint: string}
     */
    public function install(
        string $certificate,
        string $privateKey,
        ?string $chain = null,
    ): array {
        $baseUrl = rtrim((string) config('certificate-management.sidecar.url'), '/');
        $apiKey = config('certificate-management.sidecar.api_key');

        if ($baseUrl === '' || ! filter_var($baseUrl, FILTER_VALIDATE_URL)) {
            throw new RuntimeException('The Sidecar API URL is not configured correctly.');
        }

        if (! is_string($apiKey) || $apiKey === '') {
            throw new RuntimeException('The Sidecar API key is not configured.');
        }

        $expectedFingerprint = $this->certificateFingerprint($certificate);

        try {
            $response = Http::baseUrl($baseUrl)
                ->withToken($apiKey)
                ->acceptJson()
                ->asJson()
                ->connectTimeout((int) config('certificate-management.sidecar.connect_timeout', 5))
                ->timeout((int) config('certificate-management.sidecar.timeout', 90))
                ->post('/api/certificates/'.self::TARGET.'/install', [
                    'certificate' => $certificate,
                    'private_key' => $privateKey,
                    'chain' => $chain,
                ]);
        } catch (\Throwable $exception) {
            throw new RuntimeException(
                'Unable to communicate with the Sidecar certificate deployment API.',
                previous: $exception,
            );
        }

        if (! $response->successful()) {
            throw new RuntimeException(
                'Sidecar certificate deployment failed with HTTP '.$response->status().'.',
            );
        }

        $result = $response->json();

        if (
            ! is_array($result) ||
            ($result['target'] ?? null) !== self::TARGET ||
            ($result['status'] ?? null) !== 'installed' ||
            ! is_string($result['fingerprint'] ?? null) ||
            ! preg_match('/^[a-f0-9]{64}$/i', $result['fingerprint']) ||
            ! hash_equals($expectedFingerprint, strtolower($result['fingerprint']))
        ) {
            throw new RuntimeException('The Sidecar API returned an unexpected deployment response.');
        }

        return [
            'target' => self::TARGET,
            'status' => 'installed',
            'fingerprint' => $expectedFingerprint,
        ];
    }

    private function certificateFingerprint(string $certificateBundle): string
    {
        if (! preg_match(
            '/-----BEGIN CERTIFICATE-----\\s+.+?\\s+-----END CERTIFICATE-----/s',
            $certificateBundle,
            $matches,
        )) {
            throw new RuntimeException('The certificate bundle does not contain a readable leaf certificate.');
        }

        $certificate = openssl_x509_read($matches[0]);
        $fingerprint = $certificate ? openssl_x509_fingerprint($certificate, 'sha256') : false;

        if (! is_string($fingerprint) || $fingerprint === '') {
            throw new RuntimeException('Unable to calculate the certificate deployment fingerprint.');
        }

        return strtolower($fingerprint);
    }
}
