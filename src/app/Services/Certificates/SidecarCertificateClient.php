<?php

namespace App\\Services\\Certificates;

use Illuminate\\Http\\Client\\RequestException;
use Illuminate\\Support\\Facades\\Http;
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
     * @return array{target: string, status: string}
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
        } catch (\\Throwable $exception) {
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
            ($result['status'] ?? null) !== 'installed'
        ) {
            throw new RuntimeException('The Sidecar API returned an unexpected deployment response.');
        }

        return [
            'target' => self::TARGET,
            'status' => 'installed',
        ];
    }
}
