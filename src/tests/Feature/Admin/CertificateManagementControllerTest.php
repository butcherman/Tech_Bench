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
use Carbon\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class CertificateManagementControllerTest extends TestCase
{
    public function test_index_guest(): void
    {
        $this->get(route('admin.certificates.index'))
            ->assertRedirect(route('login'));

        $this->assertGuest();
    }

    public function test_index_without_manage_certificates_permission_is_forbidden(): void
    {
        /** @var User $user */
        $user = User::factory()->createQuietly(['role_id' => 4]);

        $this->actingAs($user)
            ->get(route('admin.certificates.index'))
            ->assertForbidden();
    }

    public function test_automatic_renewal_can_only_be_enabled_with_an_active_lets_encrypt_certificate(): void
    {
        /** @var User $user */
        $user = User::factory()->createQuietly(['role_id' => 1]);
        $profile = $this->makeProfile();
        $certificate = $this->makeCertificate($profile, ['status' => CertificateStatus::Active]);

        $this->actingAs($user)
            ->post(route('admin.certificates.renewal'), ['enabled' => true])
            ->assertSessionHasErrors('renewal');
        $this->assertFalse((bool) $profile->fresh()->renewal_enabled);

        $certificate->update(['source' => CertificateSource::LetsEncrypt]);
        $this->post(route('admin.certificates.renewal'), ['enabled' => true])
            ->assertRedirect(route('admin.certificates.index'));
        $this->assertTrue((bool) $profile->fresh()->renewal_enabled);

        $this->post(route('admin.certificates.renewal'), ['enabled' => false])
            ->assertRedirect(route('admin.certificates.index'));
        $this->assertFalse((bool) $profile->fresh()->renewal_enabled);
    }

    public function test_index_returns_empty_certificate_list_when_profile_has_no_certificates(): void
    {
        /** @var User $user */
        $user = User::factory()->createQuietly(['role_id' => 1]);
        $profile = $this->makeProfile();

        $this->actingAs($user)
            ->get(route('admin.certificates.index'))
            ->assertSuccessful()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Maintenance/Certificates/Index')
                ->has('certificates', 0)
                ->has('activeCertificate')
                ->has('deploymentEvents')
                ->has('canDeploy')
            );
    }

    public function test_index_returns_active_and_available_certificates_without_private_key_paths(): void
    {
        /** @var User $user */
        $user = User::factory()->createQuietly(['role_id' => 1]);
        $profile = $this->makeProfile();

        $active = $this->makeCertificate($profile, [
            'status' => CertificateStatus::Active,
            'common_name' => 'portal.example.test',
            'issuer' => 'Example Issuing CA',
            'fingerprint' => 'active-fingerprint',
            'not_before' => Carbon::now()->subDay(),
            'expires_at' => Carbon::now()->addMonths(3),
            'activated_at' => Carbon::now()->subHour(),
            'private_key_path' => 'certificates/active/private.key.enc',
        ]);

        $available = $this->makeCertificate($profile, [
            'status' => CertificateStatus::Valid,
            'common_name' => 'portal.example.test',
            'issuer' => 'Example Issuing CA',
            'fingerprint' => 'available-fingerprint',
            'not_before' => Carbon::now()->subDay(),
            'expires_at' => Carbon::now()->addMonths(6),
            'private_key_path' => 'certificates/available/private.key.enc',
        ]);

        $this->actingAs($user)
            ->get(route('admin.certificates.index'))
            ->assertSuccessful()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Maintenance/Certificates/Index')
                ->has('activeCertificate')
                ->has('deploymentEvents')
                ->has('canDeploy')
            );
    }

    public function test_index_identifies_dns_acme_attempts_that_are_renewals(): void
    {
        /** @var User $user */
        $user = User::factory()->createQuietly(['role_id' => 1]);
        $profile = $this->makeProfile();
        $certificate = $this->makeCertificate($profile, [
            'status' => CertificateStatus::Active,
            'common_name' => '*.example.test',
            'expires_at' => Carbon::now()->addDays(20),
        ]);

        $request = CertificateRequest::create([
            'profile_id' => $profile->profile_id,
            'renewal_of_certificate_id' => $certificate->certificate_id,
            'status' => CertificateRequestStatus::Pending,
            'key_algorithm' => CertificateKeyAlgorithm::Rsa,
            'key_size' => 2048,
            'common_name' => '*.example.test',
            'subject' => ['CN' => '*.example.test'],
            'sans' => ['*.example.test'],
            'csr_path' => 'certificates/test/renewal.csr',
            'private_key_path' => 'certificates/test/renewal.key.enc',
            'requested_at' => Carbon::now(),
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

        CertificateAcmeAttempt::create([
            'profile_id' => $profile->profile_id,
            'account_id' => $account->account_id,
            'request_id' => $request->request_id,
            'challenge_type' => CertificateAcmeChallengeType::Dns01,
            'status' => CertificateAcmeAttemptStatus::PendingChallenge,
            'identifiers' => ['*.example.test'],
            'challenges' => [[
                'identifier' => '*.example.test',
                'record_name' => '_acme-challenge.example.test',
                'value' => 'example-challenge-value',
                'status' => 'pending',
            ]],
            'expires_at' => Carbon::now()->addDays(7),
        ]);

        $this->actingAs($user)
            ->get(route('admin.certificates.index'))
            ->assertSuccessful()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Maintenance/Certificates/Index')
                ->has('activeCertificate')
                ->has('deploymentEvents')
                ->has('canDeploy')
            );
    }

    public function test_index_includes_recent_deployment_activity(): void
    {
        /** @var User $user */
        $user = User::factory()->createQuietly(['role_id' => 1]);
        $profile = $this->makeProfile();

        $certificate = $this->makeCertificate($profile, [
            'status' => CertificateStatus::Active,
            'common_name' => 'portal.example.test',
        ]);

        $profile->events()->create([
            'certificate_id' => $certificate->certificate_id,
            'event_type' => 'certificate.deployment_state_sync_failed',
            'status' => 'warning',
            'message' => 'Sidecar installed the certificate, but activation state needs reconciliation.',
            'metadata' => ['target' => 'tech-bench-web'],
        ]);

        $profile->events()->create([
            'certificate_id' => $certificate->certificate_id,
            'event_type' => 'certificate.deployment_state_reconciled',
            'status' => 'success',
            'message' => 'The live certificate fingerprint was confirmed.',
            'metadata' => ['target' => 'tech-bench-web', 'source_event_id' => 1],
        ]);

        $profile->events()->create([
            'certificate_id' => $certificate->certificate_id,
            'event_type' => 'certificate_request.fulfilled',
            'status' => 'success',
            'message' => 'Certificate request fulfilled.',
            'metadata' => ['source' => 'csr'],
        ]);

        $this->actingAs($user)
            ->get(route('admin.certificates.index'))
            ->assertSuccessful()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Maintenance/Certificates/Index')
                ->has('deploymentEvents', 2)
                ->has('activeCertificate')
                ->has('deploymentEvents')
                ->has('canDeploy')
            );
    }

    private function makeProfile(): CertificateProfile
    {
        return CertificateProfile::firstOrCreate(
            ['identifier' => 'tech-bench-web'],
            [
                'name' => 'Tech Bench Web',
                'consumer' => 'nginx',
            ],
        );
    }

    private function makeCertificate(
        CertificateProfile $profile,
        array $attributes = [],
    ): Certificate {
        return Certificate::create(array_merge([
            'profile_id' => $profile->profile_id,
            'source' => CertificateSource::Manual,
            'status' => CertificateStatus::Valid,
            'common_name' => 'portal.example.test',
            'certificate_path' => 'certificates/test/certificate.crt',
            'private_key_path' => 'certificates/test/private.key.enc',
            'not_before' => Carbon::now()->subDay(),
            'expires_at' => Carbon::now()->addMonths(3),
        ], $attributes));
    }
}
