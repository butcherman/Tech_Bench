<?php

namespace Tests\Feature\Admin;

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
use App\Models\User;
use App\Services\Certificates\AcmeDnsIssuanceWorkflow;
use App\Services\Certificates\AcmeOrderService;
use App\Services\Certificates\AcmeChallengeService;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class AcmeCertificateControllerTest extends TestCase
{
    public function test_guest_cannot_access_acme_certificate_actions(): void
    {
        $this->post(route('admin.certificates.acme.account'), [
            'contact_email' => 'admin@example.test',
        ])->assertRedirect(route('login'));

        $this->assertGuest();
    }

    public function test_users_without_app_settings_permission_cannot_access_acme_certificate_actions(): void
    {
        $user = User::factory()->createQuietly(['role_id' => 4]);

        $this->actingAs($user)
            ->post(route('admin.certificates.acme.account'), [
                'contact_email' => 'admin@example.test',
            ])
            ->assertForbidden();

        $this->actingAs($user)
            ->post(route('admin.certificates.requests.acme', 1), [
                'challenge_type' => 'dns-01',
            ])
            ->assertForbidden();

        $this->actingAs($user)
            ->post(route('admin.certificates.acme.process-and-issue', 1))
            ->assertForbidden();

        $this->actingAs($user)
            ->post(route('admin.certificates.acme.verify-dns', 1))
            ->assertForbidden();

        $this->actingAs($user)
            ->post(route('admin.certificates.acme.acknowledge', 1))
            ->assertForbidden();

        $this->actingAs($user)
            ->post(route('admin.certificates.acme.finalize', 1))
            ->assertForbidden();
    }

    public function test_acme_account_registration_requires_a_valid_contact_email(): void
    {
        $user = User::factory()->createQuietly(['role_id' => 1]);

        $this->actingAs($user)
            ->from(route('admin.certificates.index'))
            ->post(route('admin.certificates.acme.account'), [
                'contact_email' => 'not-an-email',
            ])
            ->assertSessionHasErrors(['contact_email'], 'default');
    }

    public function test_manual_order_creation_respects_the_lock_held_by_the_renewal_starter(): void
    {
        config(['cache.default' => 'array']);

        $user = User::factory()->createQuietly(['role_id' => 1]);
        $profile = $this->makeProfile();

        $certificate = Certificate::create([
            'profile_id' => $profile->profile_id,
            'source' => CertificateSource::Manual,
            'status' => CertificateStatus::Active,
            'common_name' => 'portal.example.test',
            'subject' => ['commonName' => 'portal.example.test'],
            'sans' => ['portal.example.test'],
            'certificate_path' => 'certificates/test/certificate.crt',
            'private_key_path' => 'certificates/test/private.key.enc',
        ]);

        $renewalRequest = CertificateRequest::create([
            'profile_id' => $profile->profile_id,
            'renewal_of_certificate_id' => $certificate->certificate_id,
            'status' => CertificateRequestStatus::Pending,
            'key_algorithm' => CertificateKeyAlgorithm::Rsa,
            'key_size' => 2048,
            'common_name' => 'portal.example.test',
            'subject' => ['CN' => 'portal.example.test'],
            'sans' => ['portal.example.test'],
            'csr_path' => 'certificates/test/renewal.csr',
            'private_key_path' => 'certificates/test/renewal.key.enc',
            'requested_at' => now(),
        ]);

        $lock = Cache::lock('certificate-renewal-acme-start:'.$renewalRequest->request_id, 1800);
        $this->assertTrue($lock->get());

        $this->mock(AcmeOrderService::class)->shouldNotReceive('create');
        $this->mock(AcmeChallengeService::class)->shouldNotReceive('prepare');

        try {
            $this->actingAs($user)
                ->from(route('admin.certificates.index'))
                ->post(route('admin.certificates.requests.acme', $renewalRequest->request_id), [
                    'challenge_type' => 'http-01',
                ])
                ->assertSessionHasErrors(['acme'], null, 'acme_error');
        } finally {
            $lock->release();
        }

        $this->assertDatabaseCount('certificate_acme_attempts', 0);
    }

    public function test_process_and_issue_redirects_for_each_workflow_state(): void
    {
        $user = User::factory()->createQuietly(['role_id' => 1]);
        $profile = $this->makeProfile();
        $attempts = [
            'issued' => $this->makeAttempt($profile, CertificateAcmeAttemptStatus::PendingChallenge),
            'issuance_pending' => $this->makeAttempt($profile, CertificateAcmeAttemptStatus::Processing),
            'authorization_pending' => $this->makeAttempt($profile, CertificateAcmeAttemptStatus::PendingChallenge),
        ];

        $workflow = $this->mock(AcmeDnsIssuanceWorkflow::class);
        foreach ([
            'issued' => 'The ACME certificate was issued, validated, and imported. It has not been installed.',
            'issuance_pending' => 'The ACME order is still processing. Select Check issuance to check again.',
            'authorization_pending' => 'DNS verification is complete. The ACME server is still processing authorization. Select Verify DNS and Issue to check again.',
        ] as $status => $message) {
            $workflow->shouldReceive('process')
                ->once()
                ->andReturn(['status' => $status, 'certificate' => null]);

            $this->actingAs($user)
                ->from(route('admin.certificates.index'))
                ->post(route('admin.certificates.acme.process-and-issue', $attempts[$status]->attempt_id))
                ->assertRedirect(route('admin.certificates.index'))
                ->assertSessionHas('success', $message);
        }
    }

    public function test_process_and_issue_cannot_access_attempts_outside_the_tech_bench_web_profile(): void
    {
        $user = User::factory()->createQuietly(['role_id' => 1]);
        $this->makeProfile();

        $otherProfile = CertificateProfile::create([
            'identifier' => 'another-profile',
            'name' => 'Another Profile',
            'consumer' => 'nginx',
        ]);
        $attempt = $this->makeAttempt($otherProfile, CertificateAcmeAttemptStatus::PendingChallenge);

        $this->actingAs($user)
            ->post(route('admin.certificates.acme.process-and-issue', $attempt->attempt_id))
            ->assertNotFound();
    }

    private function makeProfile(): CertificateProfile
    {
        return CertificateProfile::firstOrCreate(
            ['identifier' => 'tech-bench-web'],
            ['name' => 'Tech Bench Web', 'consumer' => 'nginx'],
        );
    }

    private function makeAttempt(
        CertificateProfile $profile,
        CertificateAcmeAttemptStatus $status,
    ): CertificateAcmeAttempt {
        $request = CertificateRequest::create([
            'profile_id' => $profile->profile_id,
            'status' => CertificateRequestStatus::Pending,
            'key_algorithm' => CertificateKeyAlgorithm::Rsa,
            'key_size' => 2048,
            'common_name' => 'portal.example.test',
            'subject' => ['CN' => 'portal.example.test'],
            'sans' => ['portal.example.test'],
            'csr_path' => 'certificates/test/request.csr',
            'private_key_path' => 'certificates/test/request.key.enc',
            'requested_at' => now(),
        ]);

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
            'challenge_type' => CertificateAcmeChallengeType::Dns01,
            'status' => $status,
            'identifiers' => ['portal.example.test'],
            'challenges' => [[
                'identifier' => 'portal.example.test',
                'record_name' => '_acme-challenge.portal.example.test',
                'value' => 'example-challenge-value',
                'status' => 'pending',
            ]],
            'expires_at' => now()->addDays(7),
        ]);
    }

}
