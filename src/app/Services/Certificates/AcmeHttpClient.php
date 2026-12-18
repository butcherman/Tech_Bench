<?php

namespace App\Services\Certificates;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

class AcmeHttpClient
{
    private ?array $directory = null;

    private ?string $nonce = null;

    public function __construct(
        private readonly AcmeJwsSigner $signer,
    ) {}

    /**
     * Retrieve and cache the ACME directory for this client instance.
     *
     * @return array<string, mixed>
     */
    public function directory(): array
    {
        if ($this->directory !== null) {
            return $this->directory;
        }

        $url = (string) config('certificate-management.acme.directory');

        if ($url === '' || ! filter_var($url, FILTER_VALIDATE_URL)) {
            throw new RuntimeException('The ACME directory URL is not configured correctly.');
        }

        try {
            $response = $this->request()->get($url);
        } catch (Throwable $exception) {
            throw new RuntimeException('Unable to retrieve the ACME directory.', previous: $exception);
        }

        if (! $response->successful()) {
            throw new RuntimeException(
                'ACME directory discovery failed with HTTP '.$response->status().'.',
            );
        }

        $directory = $response->json();

        foreach (['newNonce', 'newAccount', 'newOrder'] as $endpoint) {
            if (
                ! is_array($directory) ||
                ! is_string($directory[$endpoint] ?? null) ||
                ! filter_var($directory[$endpoint], FILTER_VALIDATE_URL)
            ) {
                throw new RuntimeException('The ACME directory response is missing a valid '.$endpoint.' endpoint.');
            }
        }

        return $this->directory = $directory;
    }

    /**
     * Send an ACME POST request signed with the account key.
     *
     * A badNonce response is retried once with a fresh Replay-Nonce. Other
     * ACME responses are returned to the caller for operation-specific handling.
     *
     * @param array<string, mixed>|object|null $payload
     */
    public function signedPost(
        string $url,
        array|object|null $payload,
        string $privateKeyPem,
        ?string $accountUrl = null,
    ): Response {
        $directory = $this->directory();
        $encodedPayload = $payload === null
            ? null
            : json_encode($payload, JSON_THROW_ON_ERROR);

        for ($attempt = 0; $attempt < 2; $attempt++) {
            $nonce = $this->nonce ?? $this->fetchNonce($directory['newNonce']);
            $this->nonce = null;

            $jws = $this->signer->sign(
                url: $url,
                nonce: $nonce,
                payload: $encodedPayload,
                privateKeyPem: $privateKeyPem,
                accountUrl: $accountUrl,
            );

            try {
                $response = $this->request()
                    ->withBody(json_encode($jws, JSON_THROW_ON_ERROR), 'application/jose+json')
                    ->post($url);
            } catch (Throwable $exception) {
                throw new RuntimeException('Unable to communicate with the ACME server.', previous: $exception);
            }

            $this->rememberResponseNonce($response);

            if (! $this->isBadNonce($response) || $attempt === 1) {
                return $response;
            }

            // The next iteration consumes the Replay-Nonce from this response,
            // or fetches another one if the server did not provide it.
        }

        throw new RuntimeException('The ACME request could not be completed.');
    }

    private function fetchNonce(string $url): string
    {
        try {
            $response = $this->request()->head($url);
        } catch (Throwable $exception) {
            throw new RuntimeException('Unable to retrieve an ACME Replay-Nonce.', previous: $exception);
        }

        if (! $response->successful()) {
            throw new RuntimeException(
                'ACME nonce retrieval failed with HTTP '.$response->status().'.',
            );
        }

        $nonce = $response->header('Replay-Nonce');

        if (! is_string($nonce) || $nonce === '') {
            throw new RuntimeException('The ACME server did not provide a Replay-Nonce.');
        }

        return $nonce;
    }

    private function rememberResponseNonce(Response $response): void
    {
        $nonce = $response->header('Replay-Nonce');

        $this->nonce = is_string($nonce) && $nonce !== ''
            ? $nonce
            : null;
    }

    private function isBadNonce(Response $response): bool
    {
        $type = $response->json('type');

        return $type === 'urn:ietf:params:acme:error:badNonce';
    }

    private function request(): PendingRequest
    {
        return Http::acceptJson()
            ->connectTimeout((int) config('certificate-management.acme.connect_timeout', 5))
            ->timeout((int) config('certificate-management.acme.timeout', 30));
    }
}
