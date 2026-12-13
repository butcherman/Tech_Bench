<?php

namespace Tests\Unit\Services\Certificates;

use App\Enums\CertificateAcmeAttemptStatus;
use App\Enums\CertificateAcmeChallengeType;
use App\Enums\CertificateKeyAlgorithm;
use App\Enums\CertificateRequestStatus;
use App\Models\CertificateAcmeAccount;
use App\Models\CertificateAcmeAttempt;
use App\Models\CertificateProfile;
use App\Models\CertificateRequest;
use App\Services\Certificates\AcmeOrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

class AcmeOrderServiceUnitTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'certificate-management.acme.enabled' => true,
            'certificate-management.acme.directory' => 'https://acme.example/directory',
            'certificate-management.acme.connect_timeout' => 5,
            'certificate-management.acme.timeout' => 30,
        ]);

        Storage::fake('security');
    }

    public function test_it_creates_an_order_for_the_pending_request_and_persists_the_order_details(): void
    {
        [$request, $account] = $this->createPendingRequestAndAccount();
        $this->fakeSuccessfulOrder();

        $attempt = app(AcmeOrderService::class)->create(
            $request,
            CertificateAcmeChallengeType::Dns01,
        );

        $this->assertSame(CertificateAcmeAttemptStatus::PendingChallenge, $attempt->status);
        $this->assertSame(CertificateAcmeChallengeType::Dns01, $attempt->challenge_type);
        $this->assertSame(
            ['portal.example.com', '*.portal.example.com', 'www.example.com'],
            $attempt->identifiers,
        );
        $this->assertSame('https://acme.example/order/123', $attempt->order_url);
        $this->assertSame(
            ['https://acme.example/authz/1', 'https://acme.example/authz/2'],
            $attempt->authorization_urls,
        );
        $this->assertSame('https://acme.example/order/123/finalize', $attempt->finalize_url);
        $this->assertNotNull($attempt->expires_at);
        $this->assertNull($attempt->completed_at);

        Http::assertSent(function ($httpRequest) use ($account): bool {
            if ($httpRequest->url() !== 'https://acme.example/new-order') {
                return false;
            }

            $jws = json_decode($httpRequest->body(), true, flags: JSON_THROW_ON_ERROR);
            $protected = $jws['protected'] ?? '';
            $protected .= str_repeat('=', (4 - strlen($protected) % 4) % 4);
            $decodedProtected = json_decode(
                base64_decode(strtr($protected, '-_', '+/'), true),
                true,
                flags: JSON_THROW_ON_ERROR,
            );

            $payload = $jws['payload'] ?? '';
            $payload .= str_repeat('=', (4 - strlen($payload) % 4) % 4);
            $decodedPayload = json_decode(
                base64_decode(strtr($payload, '-_', '+/'), true),
                true,
                flags: JSON_THROW_ON_ERROR,
            );

            return ($decodedProtected['kid'] ?? null) === $account->account_url
                && ($decodedPayload['identifiers'] ?? null) === [
                    ['type' => 'dns', 'value' => 'portal.example.com'],
                    ['type' => 'dns', 'value' => '*.portal.example.com'],
                    ['type' => 'dns', 'value' => 'www.example.com'],
                ];
        });
    }

    public function test_it_marks_the_attempt_failed_when_the_acme_server_rejects_the_order(): void
    {
        [$request] = $this->createPendingRequestAndAccount();

        Http::fakeSequence()
            ->push([
                'newNonce' => 'https://acme.example/new-nonce',
                'newAccount' => 'https://acme.example/new-account',
                'newOrder' => 'https://acme.example/new-order',
            ])
            ->push('', 200, ['Replay-Nonce' => 'nonce-1'])
            ->push([
                'type' => 'urn:ietf:params:acme:error:rejectedIdentifier',
                'detail' => 'The identifier is not eligible.',
            ], 400, ['Replay-Nonce' => 'nonce-2']);

        try {
            app(AcmeOrderService::class)->create($request, CertificateAcmeChallengeType::Http01);
            $this->fail('Expected ACME order creation to fail.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('HTTP 400', $exception->getMessage());
        }

        $attempt = CertificateAcmeAttempt::query()->sole();

        $this->assertSame(CertificateAcmeAttemptStatus::Failed, $attempt->status);
        $this->assertSame('order_creation_failed', $attempt->failure_code);
        $this->assertNotNull($attempt->completed_at);
        $this->assertNull($attempt->order_url);
    }

    public function test_it_rejects_wildcard_identifiers_for_http01_before_sending_a_request(): void
    {
        [$request] = $this->createPendingRequestAndAccount();

        try {
            app(AcmeOrderService::class)->create($request, CertificateAcmeChallengeType::Http01);
            $this->fail('Expected wildcard HTTP-01 order creation to be rejected.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('DNS-01', $exception->getMessage());
        }

        $this->assertDatabaseCount('certificate_acme_attempts', 0);
        Http::assertNothingSent();
    }

    public function test_it_rejects_invalid_dns_identifiers_before_sending_a_request(): void
    {
        [$request] = $this->createPendingRequestAndAccount();
        $request->forceFill(['sans' => ['valid.example.com', 'bad_name.example.com']])->save();

        $this->expectException(InvalidArgumentException::class);

        app(AcmeOrderService::class)->create($request, CertificateAcmeChallengeType::Dns01);
    }

    public function test_it_requires_a_pending_certificate_request(): void
    {
        [$request] = $this->createPendingRequestAndAccount();
        $request->forceFill(['status' => CertificateRequestStatus::Fulfilled])->save();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('pending');

        app(AcmeOrderService::class)->create($request, CertificateAcmeChallengeType::Dns01);
    }

    public function test_it_requires_a_registered_acme_account(): void
    {
        [$request, $account] = $this->createPendingRequestAndAccount();
        $account->forceFill(['status' => 'failed'])->save();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('registered ACME account');

        app(AcmeOrderService::class)->create($request, CertificateAcmeChallengeType::Dns01);
    }

    /**
     * @return array{CertificateRequest, CertificateAcmeAccount}
     */
    private function createPendingRequestAndAccount(): array
    {
        $profile = CertificateProfile::firstOrCreate(
            ['identifier' => 'tech-bench-web'],
            [
                'name' => 'Tech Bench Web',
                'consumer' => 'nginx',
                'renewal_enabled' => false,
            ],
        );

        $request = CertificateRequest::query()->create([
            'profile_id' => $profile->profile_id,
            'status' => CertificateRequestStatus::Pending,
            'key_algorithm' => CertificateKeyAlgorithm::Rsa,
            'key_size' => 2048,
            'common_name' => 'portal.example.com',
            'subject' => ['commonName' => 'portal.example.com'],
            'sans' => ['portal.example.com', '*.portal.example.com', 'www.example.com'],
            'csr_path' => 'certificate-requests/test/request.csr',
            'private_key_path' => 'certificate-requests/test/private.key.enc',
            'requested_at' => now(),
        ]);

        $privateKey = openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
            'private_key_bits' => 2048,
        ]);
        openssl_pkey_export($privateKey, $privateKeyPem);

        $privateKeyPath = 'acme/accounts/test/account.key.enc';
        Storage::disk('security')->put($privateKeyPath, Crypt::encryptString($privateKeyPem));

        $account = CertificateAcmeAccount::query()->create([
            'directory_url' => 'https://acme.example/directory',
            'directory_hash' => hash('sha256', 'https://acme.example/directory'),
            'account_url' => 'https://acme.example/acct/123',
            'contact_email' => 'admin@example.com',
            'private_key_path' => $privateKeyPath,
            'status' => 'registered',
            'registered_at' => now(),
        ]);

        return [$request, $account];
    }

    private function fakeSuccessfulOrder(): void
    {
        Http::fakeSequence()
            ->push([
                'newNonce' => 'https://acme.example/new-nonce',
                'newAccount' => 'https://acme.example/new-account',
                'newOrder' => 'https://acme.example/new-order',
            ])
            ->push('', 200, ['Replay-Nonce' => 'nonce-1'])
            ->push(
                [
                    'status' => 'pending',
                    'expires' => '2026-12-12T20:00:00Z',
                    'authorizations' => [
                        'https://acme.example/authz/1',
                        'https://acme.example/authz/2',
                    ],
                    'finalize' => 'https://acme.example/order/123/finalize',
                ],
                201,
                [
                    'Replay-Nonce' => 'nonce-2',
                    'Location' => 'https://acme.example/order/123',
                ],
            );
    }
}
