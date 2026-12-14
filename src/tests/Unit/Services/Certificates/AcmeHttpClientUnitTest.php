<?php

namespace Tests\Unit\Services\Certificates;

use App\Services\Certificates\AcmeHttpClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class AcmeHttpClientUnitTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'certificate-management.acme.directory' => 'https://acme.example/directory',
            'certificate-management.acme.connect_timeout' => 5,
            'certificate-management.acme.timeout' => 30,
        ]);
    }

    public function test_it_discovers_and_caches_the_acme_directory(): void
    {
        Http::fake([
            'https://acme.example/directory' => Http::response([
                'newNonce' => 'https://acme.example/new-nonce',
                'newAccount' => 'https://acme.example/new-account',
                'newOrder' => 'https://acme.example/new-order',
            ]),
        ]);

        $client = app(AcmeHttpClient::class);

        $directory = $client->directory();
        $this->assertSame('https://acme.example/new-order', $directory['newOrder']);

        $this->assertSame($directory, $client->directory());

        Http::assertSentCount(1);
    }

    public function test_it_rejects_an_incomplete_directory_document(): void
    {
        Http::fake([
            '*' => Http::response([
                'newNonce' => 'https://acme.example/new-nonce',
                'newAccount' => 'https://acme.example/new-account',
            ]),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('newOrder');

        app(AcmeHttpClient::class)->directory();
    }

    public function test_it_sends_a_signed_post_as_jose_json(): void
    {
        $key = openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
            'private_key_bits' => 2048,
        ]);
        openssl_pkey_export($key, $privateKeyPem);

        Http::fakeSequence()
            ->push([
                'newNonce' => 'https://acme.example/new-nonce',
                'newAccount' => 'https://acme.example/new-account',
                'newOrder' => 'https://acme.example/new-order',
            ])
            ->push('', 200, ['Replay-Nonce' => 'nonce-1'])
            ->push(['status' => 'valid'], 201, ['Replay-Nonce' => 'nonce-2']);

        $response = app(AcmeHttpClient::class)->signedPost(
            url: 'https://acme.example/new-account',
            payload: ['termsOfServiceAgreed' => true],
            privateKeyPem: $privateKeyPem,
        );

        $this->assertSame(201, $response->status());

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://acme.example/new-account'
            && $request->hasHeader('Content-Type', 'application/jose+json')
            && is_string($request->body())
            && isset(json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR)['signature'])
        );
    }


    public function test_it_encodes_an_empty_object_payload_as_json_object(): void
    {
        $key = openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
            'private_key_bits' => 2048,
        ]);
        openssl_pkey_export($key, $privateKeyPem);

        Http::fakeSequence()
            ->push([
                'newNonce' => 'https://acme.example/new-nonce',
                'newAccount' => 'https://acme.example/new-account',
                'newOrder' => 'https://acme.example/new-order',
            ])
            ->push('', 200, ['Replay-Nonce' => 'nonce-1'])
            ->push(['status' => 'pending'], 200, ['Replay-Nonce' => 'nonce-2']);

        $response = app(AcmeHttpClient::class)->signedPost(
            url: 'https://acme.example/challenge/123',
            payload: (object) [],
            privateKeyPem: $privateKeyPem,
            accountUrl: 'https://acme.example/acct/123',
        );

        $this->assertSame(200, $response->status());

        Http::assertSent(function (Request $request): bool {
            if ($request->url() !== 'https://acme.example/challenge/123') {
                return false;
            }

            $jws = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
            $encodedPayload = $jws['payload'] ?? '';
            $encodedPayload .= str_repeat('=', (4 - strlen($encodedPayload) % 4) % 4);
            $decodedPayload = base64_decode(strtr($encodedPayload, '-_', '+/'), true);

            return $decodedPayload === '{}';
        });
    }

    public function test_it_retries_a_bad_nonce_response_once(): void
    {
        $key = openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
            'private_key_bits' => 2048,
        ]);
        openssl_pkey_export($key, $privateKeyPem);

        Http::fakeSequence()
            ->push([
                'newNonce' => 'https://acme.example/new-nonce',
                'newAccount' => 'https://acme.example/new-account',
                'newOrder' => 'https://acme.example/new-order',
            ])
            ->push('', 200, ['Replay-Nonce' => 'nonce-1'])
            ->push([
                'type' => 'urn:ietf:params:acme:error:badNonce',
                'detail' => 'The nonce was rejected.',
            ], 400, ['Replay-Nonce' => 'nonce-2'])
            ->push(['status' => 'valid'], 201, ['Replay-Nonce' => 'nonce-3']);

        $response = app(AcmeHttpClient::class)->signedPost(
            url: 'https://acme.example/new-account',
            payload: ['termsOfServiceAgreed' => true],
            privateKeyPem: $privateKeyPem,
        );

        $this->assertSame(201, $response->status());
        Http::assertSentCount(4);
    }

    public function test_it_fails_when_nonce_response_has_no_replay_nonce_header(): void
    {
        Http::fakeSequence()
            ->push([
                'newNonce' => 'https://acme.example/new-nonce',
                'newAccount' => 'https://acme.example/new-account',
                'newOrder' => 'https://acme.example/new-order',
            ])
            ->push('', 200);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('did not provide a Replay-Nonce');

        app(AcmeHttpClient::class)->signedPost(
            url: 'https://acme.example/new-account',
            payload: ['termsOfServiceAgreed' => true],
            privateKeyPem: 'unused',
        );
    }
}
