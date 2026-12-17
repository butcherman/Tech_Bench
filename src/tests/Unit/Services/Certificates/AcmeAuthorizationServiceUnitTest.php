<?php

namespace Tests\Unit\Services\Certificates;

use App\Enums\CertificateAcmeAttemptStatus;
use App\Enums\CertificateAcmeChallengeType;
use App\Enums\CertificateKeyAlgorithm;
use App\Enums\CertificateSource;
use App\Enums\CertificateStatus;
use App\Models\Certificate;
use App\Models\CertificateAcmeAccount;
use App\Models\CertificateAcmeAttempt;
use App\Models\CertificateProfile;
use App\Models\CertificateRequest;
use App\Services\Certificates\AcmeAuthorizationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class AcmeAuthorizationServiceUnitTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'certificate-management.acme.directory' => 'https://acme.example/directory',
            'certificate-management.acme.connect_timeout' => 5,
            'certificate-management.acme.timeout' => 30,
            'certificate-management.acme.authorization_poll_attempts' => 3,
            'certificate-management.acme.authorization_poll_delay_ms' => 0,
        ]);

        Storage::fake('security');
    }

    public function test_it_acknowledges_verified_challenges_and_marks_the_attempt_ready_when_authorizations_are_valid(): void
    {
        [$attempt] = $this->createAttempt([
            $this->challenge('https://acme.example/authz/1', 'https://acme.example/challenge/1', 'verified', 'example.com'),
            $this->challenge('https://acme.example/authz/2', null, 'valid', 'www.example.com'),
        ]);

        Http::fakeSequence()
            ->push([
                'newNonce' => 'https://acme.example/new-nonce',
                'newAccount' => 'https://acme.example/new-account',
                'newOrder' => 'https://acme.example/new-order',
            ])
            ->push('', 200, ['Replay-Nonce' => 'nonce-1'])
            ->push(['status' => 'pending'], 200, ['Replay-Nonce' => 'nonce-2'])
            ->push(['status' => 'valid'], 200, ['Replay-Nonce' => 'nonce-3']);

        $result = app(AcmeAuthorizationService::class)->acknowledgeAndCheck($attempt);

        $this->assertSame('valid', $result['status']);
        $this->assertSame(['example.com', 'www.example.com'], $result['valid']);
        $this->assertSame([], $result['pending']);
        $this->assertSame(CertificateAcmeAttemptStatus::Processing, $attempt->fresh()->status);
        $this->assertSame('valid', $attempt->fresh()->challenges[0]['status']);
        $this->assertSame('valid', $attempt->fresh()->challenges[1]['status']);
    }


    public function test_it_acknowledges_ready_http_challenges_without_dns_verification(): void
    {
        [$attempt] = $this->createAttempt([
            $this->challenge('https://acme.example/authz/1', 'https://acme.example/challenge/1', 'ready', 'example.com'),
        ], CertificateAcmeChallengeType::Http01);

        Http::fakeSequence()
            ->push([
                'newNonce' => 'https://acme.example/new-nonce',
                'newAccount' => 'https://acme.example/new-account',
                'newOrder' => 'https://acme.example/new-order',
            ])
            ->push('', 200, ['Replay-Nonce' => 'nonce-1'])
            ->push(['status' => 'pending'], 200, ['Replay-Nonce' => 'nonce-2'])
            ->push(['status' => 'valid'], 200, ['Replay-Nonce' => 'nonce-3']);

        $result = app(AcmeAuthorizationService::class)->acknowledgeAndCheck($attempt);

        $this->assertSame('valid', $result['status']);
        $this->assertSame(['example.com'], $result['valid']);
        $this->assertSame([], $result['pending']);
        $this->assertSame(CertificateAcmeAttemptStatus::Processing, $attempt->fresh()->status);
        $this->assertSame('valid', $attempt->fresh()->challenges[0]['status']);
    }

    public function test_it_includes_the_acme_problem_details_when_challenge_acknowledgement_is_rejected(): void
    {
        [$attempt] = $this->createAttempt([
            $this->challenge('https://acme.example/authz/1', 'https://acme.example/challenge/1', 'verified', 'example.com'),
        ]);

        Http::fakeSequence()
            ->push([
                'newNonce' => 'https://acme.example/new-nonce',
                'newAccount' => 'https://acme.example/new-account',
                'newOrder' => 'https://acme.example/new-order',
            ])
            ->push('', 200, ['Replay-Nonce' => 'nonce-1'])
            ->push([
                'type' => 'urn:ietf:params:acme:error:unauthorized',
                'detail' => 'The client lacks sufficient authorization.',
                'subproblems' => [
                    [
                        'type' => 'urn:ietf:params:acme:error:dns',
                        'detail' => 'Incorrect TXT record value.',
                        'identifier' => ['type' => 'dns', 'value' => 'example.com'],
                    ],
                ],
            ], 400, ['Replay-Nonce' => 'nonce-2']);

        try {
            app(AcmeAuthorizationService::class)->acknowledgeAndCheck($attempt);
            $this->fail('Expected the ACME challenge acknowledgement to be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('HTTP 400', $exception->getMessage());
            $this->assertStringContainsString('urn:ietf:params:acme:error:unauthorized', $exception->getMessage());
            $this->assertStringContainsString('The client lacks sufficient authorization.', $exception->getMessage());
            $this->assertStringContainsString('example.com: type urn:ietf:params:acme:error:dns: Incorrect TXT record value.', $exception->getMessage());
        }

        $this->assertSame(CertificateAcmeAttemptStatus::Failed, $attempt->fresh()->status);
        $this->assertStringContainsString('Incorrect TXT record value.', $attempt->fresh()->failure_message);
    }

    public function test_it_leaves_pending_authorizations_resumable_after_bounded_polling(): void
    {
        [$attempt] = $this->createAttempt([
            $this->challenge('https://acme.example/authz/1', 'https://acme.example/challenge/1', 'verified', 'example.com'),
        ]);

        Http::fakeSequence()
            ->push([
                'newNonce' => 'https://acme.example/new-nonce',
                'newAccount' => 'https://acme.example/new-account',
                'newOrder' => 'https://acme.example/new-order',
            ])
            ->push('', 200, ['Replay-Nonce' => 'nonce-1'])
            ->push(['status' => 'pending'], 200, ['Replay-Nonce' => 'nonce-2'])
            ->push(['status' => 'pending'], 200, ['Replay-Nonce' => 'nonce-3'])
            ->push(['status' => 'pending'], 200, ['Replay-Nonce' => 'nonce-4'])
            ->push(['status' => 'pending'], 200, ['Replay-Nonce' => 'nonce-5']);

        $result = app(AcmeAuthorizationService::class)->acknowledgeAndCheck($attempt);

        $this->assertSame('pending', $result['status']);
        $this->assertSame(['example.com'], $result['pending']);
        $this->assertSame(CertificateAcmeAttemptStatus::PendingChallenge, $attempt->fresh()->status);
        $this->assertSame('acknowledged', $attempt->fresh()->challenges[0]['status']);
    }

    public function test_it_rejects_acknowledgement_until_every_challenge_is_verified(): void
    {
        [$attempt] = $this->createAttempt([
            $this->challenge('https://acme.example/authz/1', 'https://acme.example/challenge/1', 'pending', 'example.com'),
        ]);

        try {
            app(AcmeAuthorizationService::class)->acknowledgeAndCheck($attempt);
            $this->fail('Expected unverified challenge to be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('must be verified', $exception->getMessage());
        }

        $this->assertSame(CertificateAcmeAttemptStatus::Failed, $attempt->fresh()->status);
        $this->assertSame('authorization_validation_failed', $attempt->fresh()->failure_code);
    }

    public function test_it_does_not_allow_dns_challenges_to_skip_dns_verification_with_ready_status(): void
    {
        [$attempt] = $this->createAttempt([
            $this->challenge('https://acme.example/authz/1', 'https://acme.example/challenge/1', 'ready', 'example.com'),
        ]);

        try {
            app(AcmeAuthorizationService::class)->acknowledgeAndCheck($attempt);
            $this->fail('Expected a DNS challenge marked ready to be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('must be verified', $exception->getMessage());
        }

        $this->assertSame(CertificateAcmeAttemptStatus::Failed, $attempt->fresh()->status);
    }

    public function test_it_fails_the_attempt_when_the_acme_server_rejects_authorization(): void
    {
        [$attempt] = $this->createAttempt([
            $this->challenge('https://acme.example/authz/1', 'https://acme.example/challenge/1', 'verified', 'example.com'),
        ]);

        Http::fakeSequence()
            ->push([
                'newNonce' => 'https://acme.example/new-nonce',
                'newAccount' => 'https://acme.example/new-account',
                'newOrder' => 'https://acme.example/new-order',
            ])
            ->push('', 200, ['Replay-Nonce' => 'nonce-1'])
            ->push(['status' => 'pending'], 200, ['Replay-Nonce' => 'nonce-2'])
            ->push(['status' => 'invalid'], 200, ['Replay-Nonce' => 'nonce-3']);

        try {
            app(AcmeAuthorizationService::class)->acknowledgeAndCheck($attempt);
            $this->fail('Expected invalid authorization to fail.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('rejected authorization', $exception->getMessage());
        }

        $this->assertSame(CertificateAcmeAttemptStatus::Failed, $attempt->fresh()->status);
        $this->assertSame('authorization_validation_failed', $attempt->fresh()->failure_code);
        $this->assertNotNull($attempt->fresh()->completed_at);
    }

    public function test_it_does_not_fail_an_attempt_when_another_process_holds_the_authorization_lock(): void
    {
        [$attempt] = $this->createAttempt([
            $this->challenge('https://acme.example/authz/1', 'https://acme.example/challenge/1', 'verified', 'example.com'),
        ]);

        $lock = Cache::lock('certificate-acme-authorize:'.$attempt->attempt_id, 300);
        $this->assertTrue($lock->get());

        try {
            $result = app(AcmeAuthorizationService::class)->acknowledgeAndCheck($attempt);

            $this->assertSame('pending', $result['status']);
            $this->assertSame(['example.com'], $result['pending']);
            $this->assertSame(CertificateAcmeAttemptStatus::PendingChallenge, $attempt->fresh()->status);
            $this->assertNull($attempt->fresh()->failure_code);
        } finally {
            $lock->release();
        }
    }

    public function test_dns_authorization_failure_closes_a_pending_renewal_request(): void
    {
        $profile = CertificateProfile::firstOrCreate(
            ['identifier' => 'tech-bench-web'],
            ['name' => 'Tech Bench Web', 'consumer' => 'nginx', 'renewal_enabled' => false],
        );

        $certificate = Certificate::create([
            'profile_id' => $profile->profile_id,
            'source' => CertificateSource::Manual,
            'status' => CertificateStatus::Active,
            'common_name' => 'example.com',
            'subject' => ['commonName' => 'example.com'],
            'sans' => ['example.com'],
            'certificate_path' => 'certificates/test/certificate.crt',
            'private_key_path' => 'certificates/test/private.key.enc',
        ]);

        [$attempt] = $this->createAttempt([
            $this->challenge('https://acme.example/authz/1', 'https://acme.example/challenge/1', 'verified', 'example.com'),
        ], CertificateAcmeChallengeType::Dns01, $certificate->certificate_id);

        Http::fakeSequence()
            ->push([
                'newNonce' => 'https://acme.example/new-nonce',
                'newAccount' => 'https://acme.example/new-account',
                'newOrder' => 'https://acme.example/new-order',
            ])
            ->push('', 200, ['Replay-Nonce' => 'nonce-1'])
            ->push(['status' => 'pending'], 200, ['Replay-Nonce' => 'nonce-2'])
            ->push(['status' => 'invalid'], 200, ['Replay-Nonce' => 'nonce-3']);

        try {
            app(AcmeAuthorizationService::class)->acknowledgeAndCheck($attempt);
            $this->fail('Expected DNS authorization to fail.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('rejected authorization', $exception->getMessage());
        }

        $this->assertSame(CertificateAcmeAttemptStatus::Failed, $attempt->fresh()->status);
        $this->assertSame('failed', $attempt->certificateRequest->fresh()->status->value);
        $this->assertNotNull($attempt->certificateRequest->fresh()->completed_at);
    }

    private function challenge(string $authorizationUrl, ?string $challengeUrl, string $status, string $identifier): array
    {
        return [
            'authorization_url' => $authorizationUrl,
            'identifier' => $identifier,
            'wildcard' => false,
            'status' => $status,
            'challenge_url' => $challengeUrl,
            'token' => $challengeUrl ? 'token_123' : null,
            'value' => $challengeUrl ? 'expected-value' : null,
        ];
    }

    private function createAttempt(array $challenges, CertificateAcmeChallengeType $type = CertificateAcmeChallengeType::Dns01, ?int $renewalOfCertificateId = null): array
    {
        $profile = CertificateProfile::firstOrCreate(
            ['identifier' => 'tech-bench-web'],
            ['name' => 'Tech Bench Web', 'consumer' => 'nginx', 'renewal_enabled' => false],
        );

        $request = CertificateRequest::query()->create([
            'profile_id' => $profile->profile_id,
            'status' => 'pending',
            'renewal_of_certificate_id' => $renewalOfCertificateId,
            'key_algorithm' => CertificateKeyAlgorithm::Rsa,
            'key_size' => 2048,
            'common_name' => 'example.com',
            'subject' => ['commonName' => 'example.com'],
            'sans' => ['example.com', 'www.example.com'],
            'csr_path' => 'certificate-requests/test/request.csr',
            'private_key_path' => 'certificate-requests/test/private.key.enc',
            'requested_at' => now(),
        ]);

        $privateKey = openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
            'private_key_bits' => 2048,
        ]);
        openssl_pkey_export($privateKey, $privateKeyPem);

        $keyPath = 'acme/accounts/test/account.key.enc';
        Storage::disk('security')->put($keyPath, Crypt::encryptString($privateKeyPem));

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
            'challenge_type' => $type,
            'status' => CertificateAcmeAttemptStatus::PendingChallenge,
            'identifiers' => ['example.com', 'www.example.com'],
            'order_url' => 'https://acme.example/order/123',
            'authorization_urls' => array_column($challenges, 'authorization_url'),
            'challenges' => $challenges,
            'finalize_url' => 'https://acme.example/order/123/finalize',
            'expires_at' => now()->addHour(),
        ]);

        return [$attempt, $account];
    }
}
