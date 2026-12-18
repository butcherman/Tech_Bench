<?php

namespace Tests\Unit\Services\Certificates;

use App\Enums\CertificateAcmeAttemptStatus;
use App\Enums\CertificateAcmeChallengeType;
use App\Enums\CertificateKeyAlgorithm;
use App\Models\Certificate;
use App\Models\CertificateAcmeAccount;
use App\Models\CertificateAcmeAttempt;
use App\Models\CertificateProfile;
use App\Models\CertificateRequest;
use App\Services\Certificates\AcmeFinalizationService;
use App\Services\Certificates\CertificateImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class AcmeFinalizationServiceUnitTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'certificate-management.acme.directory' => 'https://acme.example/directory',
            'certificate-management.acme.connect_timeout' => 5,
            'certificate-management.acme.timeout' => 30,
            'certificate-management.acme.order_poll_attempts' => 3,
            'certificate-management.acme.order_poll_delay_ms' => 0,
            'cache.default' => 'array',
        ]);

        Storage::fake('security');
    }

    public function test_it_finalizes_a_ready_order_retrieves_the_certificate_and_fulfils_the_request(): void
    {
        [$attempt] = $this->createProcessingAttempt();
        $certificate = new Certificate;

        $this->mock(CertificateImportService::class, function ($mock) use ($certificate, $attempt): void {
            $mock->shouldReceive('fulfillRequest')
                ->once()
                ->withArgs(function (
                    CertificateRequest $request,
                    string $pem,
                    ?string $intermediatePem = null,
                    ?string $trustedCaBundle = null,
                    ?int $acmeAttemptId = null,
                ) use ($attempt): bool {
                    return $request->request_id > 0
                        && str_contains($pem, '-----BEGIN CERTIFICATE-----')
                        && $acmeAttemptId === $attempt->attempt_id;
                })
                ->andReturn($certificate);
        });

        Http::fakeSequence()
            ->push([
                'newNonce' => 'https://acme.example/new-nonce',
                'newAccount' => 'https://acme.example/new-account',
                'newOrder' => 'https://acme.example/new-order',
            ])
            ->push('', 200, ['Replay-Nonce' => 'nonce-1'])
            ->push(['status' => 'ready'], 200, ['Replay-Nonce' => 'nonce-2'])
            ->push(['status' => 'processing'], 200, ['Replay-Nonce' => 'nonce-3'])
            ->push([
                'status' => 'valid',
                'certificate' => 'https://acme.example/cert/123',
            ], 200, ['Replay-Nonce' => 'nonce-4'])
            ->push("-----BEGIN CERTIFICATE-----\nY2VydA==\n-----END CERTIFICATE-----", 200, ['Replay-Nonce' => 'nonce-5']);

        $result = app(AcmeFinalizationService::class)->finalize($attempt);

        $this->assertSame('issued', $result['status']);
        $this->assertSame($certificate, $result['certificate']);
        $this->assertSame(CertificateAcmeAttemptStatus::Issued, $attempt->fresh()->status);
        $this->assertNotNull($attempt->fresh()->completed_at);

        Http::assertSent(function ($httpRequest): bool {
            if ($httpRequest->url() !== 'https://acme.example/order/123/finalize') {
                return false;
            }

            $jws = json_decode($httpRequest->body(), true, flags: JSON_THROW_ON_ERROR);
            $payload = $jws['payload'] ?? '';
            $payload .= str_repeat('=', (4 - strlen($payload) % 4) % 4);
            $decoded = json_decode(
                base64_decode(strtr($payload, '-_', '+/'), true),
                true,
                flags: JSON_THROW_ON_ERROR,
            );

            return is_string($decoded['csr'] ?? null) && $decoded['csr'] !== '';
        });
    }


    public function test_it_recovers_a_fulfilled_request_for_the_same_acme_attempt(): void
    {
        [$attempt, $request] = $this->createProcessingAttempt();
        $request->update([
            'status' => 'fulfilled',
            'completed_at' => now(),
        ]);

        $certificate = new Certificate;

        $this->mock(CertificateImportService::class, function ($mock) use ($certificate, $attempt, $request): void {
            $mock->shouldReceive('fulfillRequest')
                ->once()
                ->withArgs(function (
                    CertificateRequest $receivedRequest,
                    string $pem,
                    ?string $intermediatePem = null,
                    ?string $trustedCaBundle = null,
                    ?int $acmeAttemptId = null,
                ) use ($request, $attempt): bool {
                    return $receivedRequest->request_id === $request->request_id
                        && str_contains($pem, '-----BEGIN CERTIFICATE-----')
                        && $acmeAttemptId === $attempt->attempt_id;
                })
                ->andReturn($certificate);
        });

        Http::fakeSequence()
            ->push([
                'newNonce' => 'https://acme.example/new-nonce',
                'newAccount' => 'https://acme.example/new-account',
                'newOrder' => 'https://acme.example/new-order',
            ])
            ->push('', 200, ['Replay-Nonce' => 'nonce-1'])
            ->push(['status' => 'processing'], 200, ['Replay-Nonce' => 'nonce-2'])
            ->push([
                'status' => 'valid',
                'certificate' => 'https://acme.example/cert/123',
            ], 200, ['Replay-Nonce' => 'nonce-3'])
            ->push("-----BEGIN CERTIFICATE-----\\nY2VydA==\\n-----END CERTIFICATE-----", 200, ['Replay-Nonce' => 'nonce-4']);

        $result = app(AcmeFinalizationService::class)->finalize($attempt);

        $this->assertSame('issued', $result['status']);
        $this->assertSame($certificate, $result['certificate']);
        $this->assertSame(CertificateAcmeAttemptStatus::Issued, $attempt->fresh()->status);
    }

    public function test_it_does_not_finalize_an_attempt_while_another_process_holds_its_lock(): void
    {
        [$attempt] = $this->createProcessingAttempt();

        $lock = Cache::lock('certificate-acme-finalize:'.$attempt->attempt_id, 300);
        $this->assertTrue($lock->get());

        try {
            $result = app(AcmeFinalizationService::class)->finalize($attempt);

            $this->assertSame('pending', $result['status']);
            $this->assertNull($result['certificate']);
            $this->assertSame(CertificateAcmeAttemptStatus::Processing, $attempt->fresh()->status);
        } finally {
            $lock->release();
        }
    }

    public function test_it_rechecks_attempt_state_after_acquiring_the_finalization_lock(): void
    {
        [$attempt] = $this->createProcessingAttempt();

        $attempt->forceFill([
            'status' => CertificateAcmeAttemptStatus::Issued,
            'completed_at' => now(),
        ])->save();

        try {
            app(AcmeFinalizationService::class)->finalize($attempt);
            $this->fail('Expected an already-issued attempt to be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Only authorized ACME attempts', $exception->getMessage());
        }

        $this->assertSame(CertificateAcmeAttemptStatus::Issued, $attempt->fresh()->status);
    }

    public function test_it_leaves_an_order_processing_when_bounded_polling_does_not_reach_valid(): void
    {
        [$attempt] = $this->createProcessingAttempt();

        Http::fakeSequence()
            ->push([
                'newNonce' => 'https://acme.example/new-nonce',
                'newAccount' => 'https://acme.example/new-account',
                'newOrder' => 'https://acme.example/new-order',
            ])
            ->push('', 200, ['Replay-Nonce' => 'nonce-1'])
            ->push(['status' => 'processing'], 200, ['Replay-Nonce' => 'nonce-2'])
            ->push(['status' => 'processing'], 200, ['Replay-Nonce' => 'nonce-3'])
            ->push(['status' => 'processing'], 200, ['Replay-Nonce' => 'nonce-4'])
            ->push(['status' => 'processing'], 200, ['Replay-Nonce' => 'nonce-5']);

        $result = app(AcmeFinalizationService::class)->finalize($attempt);

        $this->assertSame('pending', $result['status']);
        $this->assertNull($result['certificate']);
        $this->assertSame(CertificateAcmeAttemptStatus::Processing, $attempt->fresh()->status);
        $this->assertNull($attempt->fresh()->completed_at);
    }

    public function test_it_marks_an_order_failed_when_the_acme_server_reports_invalid(): void
    {
        [$attempt] = $this->createProcessingAttempt();

        Http::fakeSequence()
            ->push([
                'newNonce' => 'https://acme.example/new-nonce',
                'newAccount' => 'https://acme.example/new-account',
                'newOrder' => 'https://acme.example/new-order',
            ])
            ->push('', 200, ['Replay-Nonce' => 'nonce-1'])
            ->push(['status' => 'invalid'], 200, ['Replay-Nonce' => 'nonce-2']);

        try {
            app(AcmeFinalizationService::class)->finalize($attempt);
            $this->fail('Expected an invalid order to fail.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('invalid', $exception->getMessage());
        }

        $this->assertSame(CertificateAcmeAttemptStatus::Failed, $attempt->fresh()->status);
        $this->assertSame('order_finalization_failed', $attempt->fresh()->failure_code);
    }

    private function createProcessingAttempt(): array
    {
        $profile = CertificateProfile::firstOrCreate(
            ['identifier' => 'tech-bench-web'],
            ['name' => 'Tech Bench Web', 'consumer' => 'nginx', 'renewal_enabled' => false],
        );

        $request = CertificateRequest::query()->create([
            'profile_id' => $profile->profile_id,
            'status' => 'pending',
            'key_algorithm' => CertificateKeyAlgorithm::Rsa,
            'key_size' => 2048,
            'common_name' => 'example.com',
            'subject' => ['commonName' => 'example.com'],
            'sans' => ['example.com'],
            'csr_path' => 'certificate-requests/test/request.csr',
            'private_key_path' => 'certificate-requests/test/private.key.enc',
            'requested_at' => now(),
        ]);

        $csrKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        $csr = openssl_csr_new(['commonName' => 'example.com'], $csrKey, ['digest_alg' => 'sha256']);
        openssl_csr_export($csr, $csrPem);
        Storage::disk('security')->put($request->csr_path, $csrPem);

        $accountKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        openssl_pkey_export($accountKey, $accountKeyPem);
        $keyPath = 'acme/accounts/test/account.key.enc';
        Storage::disk('security')->put($keyPath, Crypt::encryptString($accountKeyPem));

        $account = CertificateAcmeAccount::query()->create([
            'directory_url' => 'https://acme.example/directory',
            'directory_hash' => hash('sha256', 'https://acme.example/directory'),
            'account_url' => 'https://acme.example/acct/123',
            'contact_email' => 'admin@example.com',
            'private_key_path' => $keyPath,
            'status' => 'registered',
            'registered_at' => now(),
        ]);

        $attempt = CertificateAcmeAttempt::query()->create([
            'profile_id' => $profile->profile_id,
            'account_id' => $account->account_id,
            'request_id' => $request->request_id,
            'challenge_type' => CertificateAcmeChallengeType::Dns01,
            'status' => CertificateAcmeAttemptStatus::Processing,
            'identifiers' => ['example.com'],
            'order_url' => 'https://acme.example/order/123',
            'authorization_urls' => ['https://acme.example/authz/1'],
            'finalize_url' => 'https://acme.example/order/123/finalize',
            'expires_at' => now()->addHour(),
        ]);

        return [$attempt, $request, $account];
    }
}
