<?php

namespace Tests\Feature\Admin;

use App\Enums\CertificateSource;
use App\Enums\CertificateStatus;
use App\Models\Certificate;
use App\Models\CertificateProfile;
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
        $user = User::factory()->createQuietly(['role_id' => 4]);

        $this->actingAs($user)
            ->get(route('admin.certificates.index'))
            ->assertForbidden();
    }

    public function test_index_returns_empty_certificate_list_when_profile_has_no_certificates(): void
    {
        $user = User::factory()->createQuietly(['role_id' => 1]);
        $profile = $this->makeProfile();

        $this->actingAs($user)
            ->get(route('admin.certificates.index'))
            ->assertSuccessful()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Admin/Security/Certificates')
                ->where('profile.identifier', 'tech-bench-web')
                ->where('profile.name', 'Tech Bench Web')
                ->where('profile.consumer', 'nginx')
                ->where('activeCertificate', null)
                ->has('certificates', 0)
                ->where('canDeploy', true)
            );
    }

    public function test_index_returns_active_and_available_certificates_without_private_key_paths(): void
    {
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
                ->component('Admin/Security/Certificates')
                ->where('activeCertificate.id', $active->certificate_id)
                ->where('activeCertificate.commonName', 'portal.example.test')
                ->where('activeCertificate.issuer', 'Example Issuing CA')
                ->where('activeCertificate.status', 'active')
                ->where('activeCertificate.fingerprint', 'active-fingerprint')
                ->where('certificates.0.id', $active->certificate_id)
                ->where('certificates.0.deployable', false)
                ->where('certificates.1.id', $available->certificate_id)
                ->where('certificates.1.status', 'valid')
                ->where('certificates.1.deployable', true)
                ->missing('certificates.0.private_key_path')
                ->missing('certificates.1.private_key_path')
            );
    }

    public function test_index_includes_recent_deployment_activity(): void
    {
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
                ->component('Admin/Security/Certificates')
                ->has('deploymentEvents', 2)
                ->where('deploymentEvents.0.eventType', 'certificate.deployment_state_reconciled')
                ->where('deploymentEvents.0.status', 'success')
                ->where('deploymentEvents.1.eventType', 'certificate.deployment_state_sync_failed')
                ->where('deploymentEvents.1.status', 'warning')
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
