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
use App\Services\Certificates\AcmeChallengeService;
use App\Services\Certificates\AcmeOrderService;
use App\Services\Certificates\CertificateRenewalAcmeRetryPolicy;
use App\Services\Certificates\CertificateRenewalAcmeStarter;
use App\Services\Certificates\CertificateRenewalFailureNotifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Mockery;
use Tests\TestCase;

class CertificateRenewalAcmeStarterUnitTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cache.default' => 'array',
            'certificate-management.acme.enabled' => true,
        ]);
    }

    public function test_it_skips_a_request_when_another_process_holds_its_start_lock(): void
    {
        $request = $this->createRenewalRequest();
        $lock = Cache::store('array')->lock('certificate-renewal-acme-start:'.$request->request_id, 1800);

        $this->assertTrue($lock->get());

        $orders = Mockery::mock(AcmeOrderService::class);
        $orders->shouldNotReceive('create');

        $starter = new CertificateRenewalAcmeStarter(
            $orders,
            Mockery::mock(AcmeChallengeService::class),
            app(CertificateRenewalAcmeRetryPolicy::class),
            Mockery::mock(CertificateRenewalFailureNotifier::class),
        );

        try {
            $this->assertSame(
                ['started' => 0, 'skipped' => 1, 'failed' => 0],
                $starter->start(),
            );
            $this->assertDatabaseCount('certificate_acme_attempts', 0);
        } finally {
            $lock->release();
        }
    }

    public function test_it_creates_only_one_order_and_prepares_its_challenges_for_an_unattempted_request(): void
    {
        $request = $this->createRenewalRequest();
        $account = CertificateAcmeAccount::query()->create([
            'directory_url' => 'https://acme.example/directory',
            'directory_hash' => hash('sha256', 'https://acme.example/directory'),
            'account_url' => 'https://acme.example/acct/123',
            'contact_email' => 'admin@example.test',
            'private_key_path' => 'acme/accounts/test/account.key.enc',
            'status' => 'registered',
            'registered_at' => now(),
        ]);

        $attempt = new CertificateAcmeAttempt([
            'profile_id' => $request->profile_id,
            'account_id' => $account->account_id,
            'request_id' => $request->request_id,
            'challenge_type' => CertificateAcmeChallengeType::Http01,
            'status' => CertificateAcmeAttemptStatus::PendingChallenge,
            'identifiers' => ['portal.example.test'],
        ]);

        $orders = Mockery::mock(AcmeOrderService::class);
        $orders->shouldReceive('create')
            ->once()
            ->with(Mockery::on(fn (CertificateRequest $candidate): bool => $candidate->request_id === $request->request_id), CertificateAcmeChallengeType::Http01)
            ->andReturnUsing(function () use ($attempt): CertificateAcmeAttempt {
                $attempt->save();

                return $attempt;
            });

        $challenges = Mockery::mock(AcmeChallengeService::class);
        $challenges->shouldReceive('prepare')->once()->with($attempt);

        $starter = new CertificateRenewalAcmeStarter(
            $orders,
            $challenges,
            app(CertificateRenewalAcmeRetryPolicy::class),
            Mockery::mock(CertificateRenewalFailureNotifier::class),
        );

        $this->assertSame(
            ['started' => 1, 'skipped' => 0, 'failed' => 0],
            $starter->start(),
        );

        $this->assertDatabaseCount('certificate_acme_attempts', 1);
        $this->assertDatabaseHas('certificate_events', [
            'request_id' => $request->request_id,
            'event_type' => 'certificate.renewal_acme_started',
        ]);
    }

    private function createRenewalRequest(): CertificateRequest
    {
        $profile = CertificateProfile::firstOrCreate(
            ['identifier' => 'tech-bench-web'],
            ['name' => 'Tech Bench Web', 'consumer' => 'nginx', 'renewal_enabled' => true],
        );

        $certificate = Certificate::query()->create([
            'profile_id' => $profile->profile_id,
            'source' => CertificateSource::Manual,
            'status' => CertificateStatus::Active,
            'common_name' => 'portal.example.test',
            'subject' => ['commonName' => 'portal.example.test'],
            'sans' => ['portal.example.test'],
            'certificate_path' => 'certificates/test/certificate.crt',
            'private_key_path' => 'certificates/test/private.key.enc',
        ]);

        return CertificateRequest::query()->create([
            'profile_id' => $profile->profile_id,
            'renewal_of_certificate_id' => $certificate->certificate_id,
            'status' => CertificateRequestStatus::Pending,
            'key_algorithm' => CertificateKeyAlgorithm::Rsa,
            'key_size' => 2048,
            'common_name' => 'portal.example.test',
            'subject' => ['commonName' => 'portal.example.test'],
            'sans' => ['portal.example.test'],
            'csr_path' => 'certificate-requests/test/request.csr',
            'private_key_path' => 'certificate-requests/test/private.key.enc',
            'requested_at' => now(),
        ]);
    }
}
