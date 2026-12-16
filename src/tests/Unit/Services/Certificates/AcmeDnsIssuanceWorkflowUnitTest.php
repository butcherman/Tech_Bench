<?php

namespace Tests\Unit\Services\Certificates;

use App\Enums\CertificateAcmeAttemptStatus;
use App\Enums\CertificateAcmeChallengeType;
use App\Models\CertificateAcmeAttempt;
use App\Services\Certificates\AcmeAuthorizationService;
use App\Services\Certificates\AcmeDnsChallengeVerifier;
use App\Services\Certificates\AcmeDnsIssuanceWorkflow;
use App\Services\Certificates\AcmeFinalizationService;
use Mockery;
use Tests\TestCase;

class AcmeDnsIssuanceWorkflowUnitTest extends TestCase
{
    public function test_it_verifies_dns_then_authorizes_and_finalizes_the_order(): void
    {
        $attempt = $this->createAcmeAttempt(CertificateAcmeAttemptStatus::PendingChallenge, [
            ['status' => 'pending'],
        ]);

        $verifier = Mockery::mock(AcmeDnsChallengeVerifier::class);
        $verifier->shouldReceive('verify')->once()->with($attempt);

        $authorizations = Mockery::mock(AcmeAuthorizationService::class);
        $authorizations->shouldReceive('acknowledgeAndCheck')
            ->once()
            ->with($attempt)
            ->andReturnUsing(function () use ($attempt): array {
                $attempt->forceFill(['status' => CertificateAcmeAttemptStatus::Processing]);

                return ['status' => 'valid', 'valid' => ['example.com'], 'pending' => []];
            });

        $attempt->shouldReceive('refresh')->once()->andReturnSelf();

        $finalization = Mockery::mock(AcmeFinalizationService::class);
        $finalization->shouldReceive('finalize')
            ->once()
            ->with($attempt)
            ->andReturn(['status' => 'issued', 'certificate' => null]);

        $result = (new AcmeDnsIssuanceWorkflow($verifier, $authorizations, $finalization))
            ->process($attempt);

        $this->assertSame('issued', $result['status']);
        $this->assertNull($result['certificate']);
    }

    public function test_it_resumes_pending_authorization_without_rechecking_verified_dns(): void
    {
        $attempt = $this->createAcmeAttempt(CertificateAcmeAttemptStatus::PendingChallenge, [
            ['status' => 'acknowledged'],
        ]);

        $verifier = Mockery::mock(AcmeDnsChallengeVerifier::class);
        $verifier->shouldNotReceive('verify');

        $authorizations = Mockery::mock(AcmeAuthorizationService::class);
        $authorizations->shouldReceive('acknowledgeAndCheck')
            ->once()
            ->with($attempt)
            ->andReturn(['status' => 'pending', 'valid' => [], 'pending' => ['example.com']]);

        $finalization = Mockery::mock(AcmeFinalizationService::class);
        $finalization->shouldNotReceive('finalize');

        $result = (new AcmeDnsIssuanceWorkflow($verifier, $authorizations, $finalization))
            ->process($attempt);

        $this->assertSame('authorization_pending', $result['status']);
        $this->assertNull($result['certificate']);
    }

    public function test_it_resumes_order_finalization_without_repeating_dns_or_authorization(): void
    {
        $attempt = $this->createAcmeAttempt(CertificateAcmeAttemptStatus::Processing, [
            ['status' => 'valid'],
        ]);

        $verifier = Mockery::mock(AcmeDnsChallengeVerifier::class);
        $verifier->shouldNotReceive('verify');

        $authorizations = Mockery::mock(AcmeAuthorizationService::class);
        $authorizations->shouldNotReceive('acknowledgeAndCheck');

        $finalization = Mockery::mock(AcmeFinalizationService::class);
        $finalization->shouldReceive('finalize')
            ->once()
            ->with($attempt)
            ->andReturn(['status' => 'pending', 'certificate' => null]);

        $result = (new AcmeDnsIssuanceWorkflow($verifier, $authorizations, $finalization))
            ->process($attempt);

        $this->assertSame('issuance_pending', $result['status']);
        $this->assertNull($result['certificate']);
    }

    private function createAcmeAttempt(CertificateAcmeAttemptStatus $status, array $challenges): CertificateAcmeAttempt
    {
        $attempt = Mockery::mock(CertificateAcmeAttempt::class)->makePartial();
        $attempt->forceFill([
            'status' => $status,
            'challenge_type' => CertificateAcmeChallengeType::Dns01,
            'challenges' => $challenges,
        ]);

        return $attempt;
    }
}
