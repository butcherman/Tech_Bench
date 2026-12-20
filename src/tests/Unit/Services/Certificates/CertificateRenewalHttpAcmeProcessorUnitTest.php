<?php

namespace Tests\Unit\Services\Certificates;

use App\Enums\CertificateAcmeAttemptStatus;
use App\Enums\CertificateAcmeChallengeType;
use App\Enums\CertificateKeyAlgorithm;
use App\Enums\CertificateRequestStatus;
use App\Enums\CertificateSource;
use App\Enums\CertificateStatus;
use App\Models\Certificate;
use App\Models\CertificateAcmeAccount;
use App\Models\CertificateAcmeAttempt;
use App\Models\CertificateProfile;
use App\Models\CertificateRequest;
use App\Services\Certificates\AcmeAuthorizationService;
use App\Services\Certificates\AcmeFinalizationService;
use App\Services\Certificates\AcmeHttpChallengeVerifier;
use App\Services\Certificates\CertificateDeploymentService;
use App\Services\Certificates\CertificateRenewalFailureNotifier;
use App\Services\Certificates\CertificateRenewalHttpAcmeProcessor;
use App\Services\Certificates\SidecarCertificateClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

class CertificateRenewalHttpAcmeProcessorUnitTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_retries_pending_failure_notifications_when_acme_is_disabled_or_profile_is_missing(): void
    {
        $verifier = Mockery::mock(AcmeHttpChallengeVerifier::class);
        $verifier->shouldNotReceive('verify');

        $authorizations = Mockery::mock(AcmeAuthorizationService::class);
        $authorizations->shouldNotReceive('acknowledgeAndCheck');

        $finalization = Mockery::mock(AcmeFinalizationService::class);
        $finalization->shouldNotReceive('finalize');

        $notifier = Mockery::mock(CertificateRenewalFailureNotifier::class);
        $notifier->shouldReceive('dispatchPendingNotifications')->twice()->andReturn(0);
        $notifier->shouldNotReceive('notifyIfExhausted');

        $deployment = Mockery::mock(CertificateDeploymentService::class);
        $deployment->shouldNotReceive('deploy');

        $processor = new CertificateRenewalHttpAcmeProcessor(
            $verifier,
            $authorizations,
            $finalization,
            $notifier,
            $deployment,
        );

        config(['certificate-management.acme.enabled' => false]);

        $this->assertSame(['issued' => 0, 'waiting' => 0, 'failed' => 0], $processor->process());

        // No profile is created in this test. Pending alerts must still be
        // retried before the processor exits for the missing profile.
        config(['certificate-management.acme.enabled' => true]);

        $this->assertSame(['issued' => 0, 'waiting' => 0, 'failed' => 0], $processor->process());
    }

    public function test_it_processes_http01_renewals_and_deploys_the_issued_certificate(): void
    {
        config(['certificate-management.acme.enabled' => true]);

        $profile = $this->makeProfile();
        $sourceCertificate = $this->makeSourceCertificate($profile);
        $renewalRequest = $this->makeRequest($profile, $sourceCertificate);
        $renewalAttempt = $this->makeAttempt(
            $profile,
            $renewalRequest,
            CertificateAcmeChallengeType::Http01,
            CertificateAcmeAttemptStatus::PendingChallenge,
        );

        $ordinaryRequest = $this->makeRequest($profile, null);
        $this->makeAttempt(
            $profile,
            $ordinaryRequest,
            CertificateAcmeChallengeType::Http01,
            CertificateAcmeAttemptStatus::PendingChallenge,
        );

        $dnsRequest = $this->makeRequest($profile, $sourceCertificate);
        $this->makeAttempt(
            $profile,
            $dnsRequest,
            CertificateAcmeChallengeType::Dns01,
            CertificateAcmeAttemptStatus::PendingChallenge,
        );

        $verifier = Mockery::mock(AcmeHttpChallengeVerifier::class);
        $verifier->shouldNotReceive('verify');

        $authorizations = Mockery::mock(AcmeAuthorizationService::class);
        $authorizations->shouldReceive('acknowledgeAndCheck')
            ->once()
            ->with(Mockery::on(fn (CertificateAcmeAttempt $attempt): bool =>
                $attempt->is($renewalAttempt)
            ))
            ->andReturnUsing(function (CertificateAcmeAttempt $attempt): array {
                $attempt->forceFill(['status' => CertificateAcmeAttemptStatus::Processing])->save();

                return ['status' => 'valid', 'valid' => ['portal.example.test'], 'pending' => []];
            });

        $finalization = Mockery::mock(AcmeFinalizationService::class);
        $finalization->shouldReceive('finalize')
            ->once()
            ->with(Mockery::on(fn (CertificateAcmeAttempt $attempt): bool =>
                $attempt->is($renewalAttempt)
            ))
            ->andReturnUsing(function (CertificateAcmeAttempt $attempt) use ($profile, $renewalRequest): array {
                Storage::disk('security')->put('certificates/issued/certificate.crt', 'renewed-certificate');
                Storage::disk('security')->put('certificates/issued/private.key.enc', Crypt::encryptString('renewed-private-key'));
                Storage::disk('security')->put('certificates/issued/intermediate.crt', 'renewed-chain');

                $certificate = Certificate::create([
                    'profile_id' => $profile->profile_id,
                    'source' => CertificateSource::LetsEncrypt,
                    'status' => CertificateStatus::Valid,
                    'common_name' => 'portal.example.test',
                    'not_before' => now()->subMinute(),
                    'expires_at' => now()->addDays(90),
                    'certificate_path' => 'certificates/issued/certificate.crt',
                    'chain_path' => 'certificates/issued/intermediate.crt',
                    'private_key_path' => 'certificates/issued/private.key.enc',
                ]);

                $attempt->forceFill(['status' => CertificateAcmeAttemptStatus::Issued])->save();
                $renewalRequest->forceFill([
                    'status' => CertificateRequestStatus::Fulfilled,
                    'completed_at' => now(),
                ])->save();

                $profile->events()->create([
                    'certificate_id' => $certificate->certificate_id,
                    'request_id' => $renewalRequest->request_id,
                    'event_type' => 'certificate_request.fulfilled',
                    'status' => 'success',
                    'message' => 'The ACME certificate was imported.',
                    'metadata' => ['acme_attempt_id' => $attempt->attempt_id],
                ]);

                return ['status' => 'issued', 'certificate' => $certificate];
            });

        $notifier = Mockery::mock(CertificateRenewalFailureNotifier::class);
        $notifier->shouldReceive('dispatchPendingNotifications')->andReturn(0);
        $notifier->shouldNotReceive('notifyIfExhausted');

        Storage::fake('security');
        $sidecar = Mockery::mock(SidecarCertificateClient::class);
        $sidecar->shouldReceive('install')
            ->once()
            ->with('renewed-certificate', 'renewed-private-key', 'renewed-chain')
            ->andReturn(['target' => 'tech-bench-web', 'status' => 'installed']);
        $deployment = new CertificateDeploymentService($sidecar);

        $results = (new CertificateRenewalHttpAcmeProcessor(
            $verifier,
            $authorizations,
            $finalization,
            $notifier,
            $deployment,
        ))->process();

        $this->assertSame(['issued' => 1, 'waiting' => 0, 'failed' => 0], $results);
        $this->assertDatabaseHas('certificate_events', [
            'profile_id' => $profile->profile_id,
            'request_id' => $renewalRequest->request_id,
            'event_type' => 'certificate.renewal_acme_issued',
            'status' => 'issued',
        ]);
        $this->assertSame(CertificateAcmeAttemptStatus::Issued, $renewalAttempt->fresh()->status);
        $this->assertSame(CertificateStatus::Active, Certificate::query()
            ->where('profile_id', $profile->profile_id)
            ->where('source', CertificateSource::LetsEncrypt->value)
            ->firstOrFail()->status);
        $this->assertSame(CertificateStatus::Superseded, $sourceCertificate->fresh()->status);
        $this->assertDatabaseHas('certificate_events', [
            'profile_id' => $profile->profile_id,
            'event_type' => 'certificate.deployed',
            'status' => 'success',
        ]);
        $this->assertDatabaseHas('certificate_events', [
            'profile_id' => $profile->profile_id,
            'request_id' => $renewalRequest->request_id,
            'event_type' => 'certificate.renewal_acme_issued',
            'status' => 'issued',
            'metadata->deployed' => true,
        ]);

        // A subsequent scheduler run must recover the already-issued attempt
        // without calling finalization again or duplicating the renewal event.
        $replayedResults = (new CertificateRenewalHttpAcmeProcessor(
            $verifier,
            $authorizations,
            $finalization,
            $notifier,
            $deployment,
        ))->process();

        $this->assertSame(['issued' => 1, 'waiting' => 0, 'failed' => 0], $replayedResults);
        $this->assertSame(1, $renewalRequest->events()
            ->where('event_type', 'certificate.renewal_acme_issued')
            ->count());
    }

    public function test_it_does_not_automatically_deploy_wildcard_renewals(): void
    {
        config(['certificate-management.acme.enabled' => true]);

        $profile = $this->makeProfile();
        $sourceCertificate = $this->makeSourceCertificate($profile);
        $request = $this->makeRequest($profile, $sourceCertificate);
        $request->update([
            'common_name' => '*.example.test',
            'sans' => ['*.example.test'],
            'status' => CertificateRequestStatus::Fulfilled,
            'completed_at' => now(),
        ]);

        $attempt = $this->makeAttempt(
            $profile,
            $request,
            CertificateAcmeChallengeType::Http01,
            CertificateAcmeAttemptStatus::Issued,
        );

        $issuedCertificate = Certificate::create([
            'profile_id' => $profile->profile_id,
            'source' => CertificateSource::LetsEncrypt,
            'status' => CertificateStatus::Valid,
            'common_name' => '*.example.test',
            'certificate_path' => 'certificates/issued/wildcard.crt',
            'private_key_path' => 'certificates/issued/wildcard.key.enc',
        ]);

        $profile->events()->create([
            'certificate_id' => $issuedCertificate->certificate_id,
            'request_id' => $request->request_id,
            'event_type' => 'certificate_request.fulfilled',
            'status' => 'success',
            'message' => 'The ACME certificate was imported.',
            'metadata' => ['acme_attempt_id' => $attempt->attempt_id],
        ]);

        $verifier = Mockery::mock(AcmeHttpChallengeVerifier::class);
        $verifier->shouldNotReceive('verify');

        $authorizations = Mockery::mock(AcmeAuthorizationService::class);
        $authorizations->shouldNotReceive('acknowledgeAndCheck');

        $finalization = Mockery::mock(AcmeFinalizationService::class);
        $finalization->shouldNotReceive('finalize');

        $notifier = Mockery::mock(CertificateRenewalFailureNotifier::class);
        $notifier->shouldReceive('dispatchPendingNotifications')->andReturn(0);
        $notifier->shouldNotReceive('notifyIfExhausted');

        $deployment = Mockery::mock(CertificateDeploymentService::class);
        $deployment->shouldNotReceive('deploy');

        $results = (new CertificateRenewalHttpAcmeProcessor(
            $verifier,
            $authorizations,
            $finalization,
            $notifier,
            $deployment,
        ))->process();

        $this->assertSame(['issued' => 1, 'waiting' => 0, 'failed' => 0], $results);
        $this->assertSame(CertificateStatus::Valid, $issuedCertificate->fresh()->status);
        $this->assertDatabaseHas('certificate_events', [
            'profile_id' => $profile->profile_id,
            'request_id' => $request->request_id,
            'event_type' => 'certificate.renewal_acme_issued',
            'status' => 'issued',
            'metadata->deployed' => false,
        ]);
    }

    public function test_it_recovers_an_issued_attempt_when_the_worker_crashed_before_recording_the_renewal_event(): void
    {
        config(['certificate-management.acme.enabled' => true]);

        $profile = $this->makeProfile();
        $sourceCertificate = $this->makeSourceCertificate($profile);
        $request = $this->makeRequest($profile, $sourceCertificate);
        $request->update([
            'status' => CertificateRequestStatus::Fulfilled,
            'completed_at' => now(),
        ]);
        $attempt = $this->makeAttempt(
            $profile,
            $request,
            CertificateAcmeChallengeType::Http01,
            CertificateAcmeAttemptStatus::Issued,
        );

        $issuedCertificate = Certificate::create([
            'profile_id' => $profile->profile_id,
            'source' => CertificateSource::Csr,
            'status' => CertificateStatus::Valid,
            'common_name' => 'portal.example.test',
            'certificate_path' => 'certificates/issued/certificate.crt',
            'private_key_path' => 'certificates/issued/private.key.enc',
        ]);

        $profile->events()->create([
            'certificate_id' => $issuedCertificate->certificate_id,
            'request_id' => $request->request_id,
            'event_type' => 'certificate_request.fulfilled',
            'status' => 'success',
            'message' => 'The ACME certificate was imported.',
            'metadata' => ['acme_attempt_id' => $attempt->attempt_id],
        ]);

        $verifier = Mockery::mock(AcmeHttpChallengeVerifier::class);
        $verifier->shouldNotReceive('verify');

        $authorizations = Mockery::mock(AcmeAuthorizationService::class);
        $authorizations->shouldNotReceive('acknowledgeAndCheck');

        $finalization = Mockery::mock(AcmeFinalizationService::class);
        $finalization->shouldNotReceive('finalize');

        $notifier = Mockery::mock(CertificateRenewalFailureNotifier::class);
        $notifier->shouldReceive('dispatchPendingNotifications')->andReturn(0);
        $notifier->shouldNotReceive('notifyIfExhausted');

        $deployment = Mockery::mock(CertificateDeploymentService::class);
        $deployment->shouldReceive('deploy')->once()->andReturnUsing(
            function (Certificate $certificate) use ($sourceCertificate): Certificate {
                $sourceCertificate->update(['status' => CertificateStatus::Superseded]);
                $certificate->update(['status' => CertificateStatus::Active]);

                return $certificate->fresh();
            },
        );

        $results = (new CertificateRenewalHttpAcmeProcessor(
            $verifier,
            $authorizations,
            $finalization,
            $notifier,
            $deployment,
        ))->process();

        $this->assertSame(['issued' => 1, 'waiting' => 0, 'failed' => 0], $results);
        $this->assertDatabaseHas('certificate_events', [
            'profile_id' => $profile->profile_id,
            'request_id' => $request->request_id,
            'event_type' => 'certificate.renewal_acme_issued',
            'status' => 'issued',
        ]);
        $this->assertSame(1, $request->events()
            ->where('event_type', 'certificate.renewal_acme_issued')
            ->count());
        $this->assertSame(CertificateAcmeAttemptStatus::Issued, $attempt->fresh()->status);

        // Reprocessing the recovered attempt is safe and must not duplicate
        // the event or invoke ACME authorization/finalization again.
        $replayedResults = (new CertificateRenewalHttpAcmeProcessor(
            $verifier,
            $authorizations,
            $finalization,
            $notifier,
            $deployment,
        ))->process();

        $this->assertSame(['issued' => 1, 'waiting' => 0, 'failed' => 0], $replayedResults);
        $this->assertSame(1, $request->events()
            ->where('event_type', 'certificate.renewal_acme_issued')
            ->count());
    }

    public function test_it_marks_expired_http_renewal_challenges_failed_without_contacting_acme(): void
    {
        config(['certificate-management.acme.enabled' => true]);

        $profile = $this->makeProfile();
        $sourceCertificate = $this->makeSourceCertificate($profile);
        $request = $this->makeRequest($profile, $sourceCertificate);
        $attempt = $this->makeAttempt(
            $profile,
            $request,
            CertificateAcmeChallengeType::Http01,
            CertificateAcmeAttemptStatus::PendingChallenge,
            now()->subMinute(),
        );

        $verifier = Mockery::mock(AcmeHttpChallengeVerifier::class);
        $verifier->shouldNotReceive('verify');

        $authorizations = Mockery::mock(AcmeAuthorizationService::class);
        $authorizations->shouldNotReceive('acknowledgeAndCheck');

        $finalization = Mockery::mock(AcmeFinalizationService::class);
        $finalization->shouldNotReceive('finalize');

        $notifier = Mockery::mock(CertificateRenewalFailureNotifier::class);
        $notifier->shouldReceive('dispatchPendingNotifications')->andReturn(0);
        $notifier->shouldReceive('notifyIfExhausted')->once()->with(Mockery::on(
            fn (CertificateRequest $candidate): bool => $candidate->is($request),
        ));

        $deployment = Mockery::mock(CertificateDeploymentService::class);
        $deployment->shouldNotReceive('deploy');

        $results = (new CertificateRenewalHttpAcmeProcessor(
            $verifier,
            $authorizations,
            $finalization,
            $notifier,
            $deployment,
        ))->process();

        $this->assertSame(['issued' => 0, 'waiting' => 0, 'failed' => 1], $results);
        $this->assertSame(CertificateAcmeAttemptStatus::Failed, $attempt->fresh()->status);
        $this->assertSame('http_challenge_expired', $attempt->fresh()->failure_code);
        $this->assertDatabaseHas('certificate_events', [
            'profile_id' => $profile->profile_id,
            'request_id' => $request->request_id,
            'event_type' => 'certificate.renewal_acme_failed',
            'status' => 'failed',
        ]);
    }

    private function makeProfile(): CertificateProfile
    {
        return CertificateProfile::firstOrCreate(
            ['identifier' => 'tech-bench-web'],
            ['name' => 'Tech Bench Web', 'consumer' => 'nginx'],
        );
    }

    private function makeSourceCertificate(CertificateProfile $profile): Certificate
    {
        return Certificate::create([
            'profile_id' => $profile->profile_id,
            'source' => CertificateSource::Manual,
            'status' => CertificateStatus::Active,
            'common_name' => 'portal.example.test',
            'certificate_path' => 'certificates/source/certificate.crt',
            'private_key_path' => 'certificates/source/private.key.enc',
            'not_before' => now()->subDay(),
            'expires_at' => now()->addDays(10),
        ]);
    }

    private function makeRequest(CertificateProfile $profile, ?Certificate $renewalOf): CertificateRequest
    {
        return CertificateRequest::create([
            'profile_id' => $profile->profile_id,
            'status' => CertificateRequestStatus::Pending,
            'key_algorithm' => CertificateKeyAlgorithm::Rsa,
            'key_size' => 2048,
            'common_name' => 'portal.example.test',
            'subject' => ['CN' => 'portal.example.test'],
            'sans' => ['portal.example.test'],
            'csr_path' => 'certificates/test/request.csr',
            'private_key_path' => 'certificates/test/request.key.enc',
            'renewal_of_certificate_id' => $renewalOf?->certificate_id,
            'requested_at' => now(),
        ]);
    }

    private function makeAttempt(
        CertificateProfile $profile,
        CertificateRequest $request,
        CertificateAcmeChallengeType $challengeType,
        CertificateAcmeAttemptStatus $status,
        mixed $expiresAt = null,
    ): CertificateAcmeAttempt {
        $account = CertificateAcmeAccount::firstOrCreate(
            ['directory_hash' => hash('sha256', 'https://acme.example.test/directory')],
            [
                'directory_url' => 'https://acme.example.test/directory',
                'contact_email' => 'admin@example.test',
                'private_key_path' => 'certificates/acme/account.key.enc',
                'status' => 'registered',
                'account_url' => 'https://acme.example.test/account/1',
            ],
        );

        return CertificateAcmeAttempt::create([
            'profile_id' => $profile->profile_id,
            'account_id' => $account->account_id,
            'request_id' => $request->request_id,
            'challenge_type' => $challengeType,
            'status' => $status,
            'identifiers' => ['portal.example.test'],
            'challenges' => [[
                'identifier' => 'portal.example.test',
                'token' => 'test-token',
                'record_name' => '_acme-challenge.portal.example.test',
                'value' => 'test-challenge-value',
                'status' => 'pending',
            ]],
            'expires_at' => $expiresAt ?? now()->addDays(7),
        ]);
    }
}
