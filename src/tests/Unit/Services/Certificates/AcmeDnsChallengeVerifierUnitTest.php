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
use App\Services\Certificates\AcmeDnsChallengeVerifier;
use App\Services\Certificates\DnsTxtRecordResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class AcmeDnsChallengeVerifierUnitTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Keep DNS verification tests deterministic; production retains bounded retries.
        config([
            'certificate-management.acme.dns_verification_attempts' => 1,
            'certificate-management.acme.dns_verification_delay_ms' => 0,
        ]);
    }

    public function test_it_verifies_every_pending_dns_txt_record_and_persists_the_verified_status(): void
    {
        $attempt = $this->createAttempt([
            $this->challenge('example.com', '_acme-challenge.example.com', 'expected-one'),
            $this->challenge('*.example.net', '_acme-challenge.example.net', 'expected-two'),
        ]);

        $resolver = $this->mock(DnsTxtRecordResolver::class);
        $resolver->shouldReceive('records')
            ->once()
            ->with('_acme-challenge.example.com')
            ->andReturn(['unrelated-value', 'expected-one']);
        $resolver->shouldReceive('records')
            ->once()
            ->with('_acme-challenge.example.net')
            ->andReturn(['expected-two']);

        $verified = (new AcmeDnsChallengeVerifier($resolver))->verify($attempt);

        $this->assertSame([
            '_acme-challenge.example.com',
            '_acme-challenge.example.net',
        ], $verified);
        $this->assertSame(CertificateAcmeAttemptStatus::PendingChallenge, $attempt->fresh()->status);
        $this->assertSame(
            ['verified', 'verified'],
            array_column($attempt->fresh()->challenges, 'status'),
        );
        $this->assertNull($attempt->fresh()->failure_message);
    }

    public function test_it_fails_the_attempt_when_any_required_txt_record_is_missing_or_incorrect(): void
    {
        $attempt = $this->createAttempt([
            $this->challenge('example.com', '_acme-challenge.example.com', 'expected-value'),
        ]);

        $resolver = $this->mock(DnsTxtRecordResolver::class);
        $resolver->shouldReceive('records')
            ->once()
            ->with('_acme-challenge.example.com')
            ->andReturn(['incorrect-value']);

        try {
            (new AcmeDnsChallengeVerifier($resolver))->verify($attempt);
            $this->fail('Expected DNS verification to fail.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString(
                '_acme-challenge.example.com',
                $exception->getMessage(),
            );
        }

        $failed = $attempt->fresh();

        $this->assertSame(CertificateAcmeAttemptStatus::Failed, $failed->status);
        $this->assertSame('dns_challenge_verification_failed', $failed->failure_code);
        $this->assertNotNull($failed->completed_at);
        $this->assertStringContainsString('_acme-challenge.example.com', $failed->failure_message);
    }

    public function test_dns_verification_failure_closes_a_pending_renewal_request(): void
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

        $attempt = $this->createAttempt([
            $this->challenge('example.com', '_acme-challenge.example.com', 'expected-value'),
        ], ['renewal_of_certificate_id' => $certificate->certificate_id]);

        $resolver = $this->mock(DnsTxtRecordResolver::class);
        $resolver->shouldReceive('records')
            ->once()
            ->with('_acme-challenge.example.com')
            ->andReturn(['incorrect-value']);

        try {
            (new AcmeDnsChallengeVerifier($resolver))->verify($attempt);
            $this->fail('Expected DNS verification to fail.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('_acme-challenge.example.com', $exception->getMessage());
        }

        $this->assertSame(CertificateAcmeAttemptStatus::Failed, $attempt->fresh()->status);
        $this->assertSame('failed', $attempt->certificateRequest->fresh()->status->value);
        $this->assertNotNull($attempt->certificateRequest->fresh()->completed_at);
    }

    public function test_it_fails_an_expired_dns_attempt_without_querying_dns(): void
    {
        $attempt = $this->createAttempt([
            $this->challenge('example.com', '_acme-challenge.example.com', 'expected-value'),
        ], ['expires_at' => now()->subMinute()]);

        $resolver = $this->mock(DnsTxtRecordResolver::class);
        $resolver->shouldNotReceive('records');

        try {
            (new AcmeDnsChallengeVerifier($resolver))->verify($attempt);
            $this->fail('Expected the expired DNS attempt to fail.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('expired', $exception->getMessage());
        }

        $this->assertSame(CertificateAcmeAttemptStatus::Failed, $attempt->fresh()->status);
        $this->assertSame('dns_challenge_verification_failed', $attempt->fresh()->failure_code);
    }

    public function test_it_rejects_non_dns_attempts_without_changing_the_attempt_status(): void
    {
        $attempt = $this->createAttempt([
            $this->challenge('example.com', null, 'expected-value'),
        ], [], CertificateAcmeChallengeType::Http01);

        $resolver = $this->mock(DnsTxtRecordResolver::class);
        $resolver->shouldNotReceive('records');

        try {
            (new AcmeDnsChallengeVerifier($resolver))->verify($attempt);
            $this->fail('Expected HTTP-01 attempts to be rejected by the DNS verifier.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('only available for DNS-01', $exception->getMessage());
        }

        $this->assertSame(CertificateAcmeAttemptStatus::PendingChallenge, $attempt->fresh()->status);
    }

    public function test_it_accepts_previously_verified_records_without_rechecking_them(): void
    {
        $attempt = $this->createAttempt([
            [
                ...$this->challenge('example.com', '_acme-challenge.example.com', 'expected-value'),
                'status' => 'verified',
            ],
        ]);

        $resolver = $this->mock(DnsTxtRecordResolver::class);
        $resolver->shouldNotReceive('records');

        $verified = (new AcmeDnsChallengeVerifier($resolver))->verify($attempt);

        $this->assertSame(['_acme-challenge.example.com'], $verified);
        $this->assertSame(CertificateAcmeAttemptStatus::PendingChallenge, $attempt->fresh()->status);
    }

    private function challenge(string $identifier, ?string $recordName, string $value): array
    {
        return [
            'identifier' => $identifier,
            'record_name' => $recordName,
            'value' => $value,
            'status' => 'pending',
        ];
    }

    private function createAttempt(
        array $challenges,
        array $attributes = [],
        CertificateAcmeChallengeType $type = CertificateAcmeChallengeType::Dns01,
    ): CertificateAcmeAttempt {
        $renewalOfCertificateId = $attributes['renewal_of_certificate_id'] ?? null;
        unset($attributes['renewal_of_certificate_id']);

        $profile = CertificateProfile::firstOrCreate(
            ['identifier' => 'tech-bench-web'],
            ['name' => 'Tech Bench Web', 'consumer' => 'nginx', 'renewal_enabled' => false],
        );

        $request = CertificateRequest::query()->create([
            'profile_id' => $profile->profile_id,
            'renewal_of_certificate_id' => $renewalOfCertificateId,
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

        $account = CertificateAcmeAccount::query()->create([
            'directory_url' => 'https://acme.example/directory',
            'directory_hash' => hash('sha256', 'https://acme.example/directory'),
            'account_url' => 'https://acme.example/acct/123',
            'contact_email' => 'admin@example.com',
            'private_key_path' => 'acme/accounts/test/account.key.enc',
            'status' => 'registered',
            'registered_at' => now(),
        ]);

        return CertificateAcmeAttempt::query()->create(array_merge([
            'profile_id' => $profile->profile_id,
            'account_id' => $account->account_id,
            'request_id' => $request->request_id,
            'challenge_type' => $type,
            'status' => CertificateAcmeAttemptStatus::PendingChallenge,
            'identifiers' => ['example.com'],
            'order_url' => 'https://acme.example/order/123',
            'authorization_urls' => ['https://acme.example/authz/1'],
            'challenges' => $challenges,
            'finalize_url' => 'https://acme.example/order/123/finalize',
            'expires_at' => now()->addHour(),
        ], $attributes));
    }
}
