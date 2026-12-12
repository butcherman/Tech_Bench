<?php

namespace Tests\\Feature\\Admin;

use App\\Models\\Certificate;
use App\\Models\\CertificateProfile;
use App\\Models\\User;
use App\\Services\\Certificates\\CertificateDeploymentService;
use Mockery;
use RuntimeException;
use Tests\\TestCase;

class DeployCertificateControllerTest extends TestCase
{
    public function test_guest_cannot_deploy_a_certificate(): void
    {
        $certificate = $this->makeCertificate();

        $this->post(route('admin.certificates.deploy', $certificate))
            ->assertRedirect(route('login'));
    }

    public function test_user_without_manage_certificates_permission_is_forbidden(): void
    {
        $certificate = $this->makeCertificate();
        $user = User::factory()->createQuietly(['role_id' => 4]);

        $this->actingAs($user)
            ->post(route('admin.certificates.deploy', $certificate))
            ->assertForbidden();
    }

    public function test_user_with_manage_certificates_permission_can_deploy(): void
    {
        $certificate = $this->makeCertificate();
        $user = User::factory()->createQuietly(['role_id' => 1]);

        $deployment = Mockery::mock(CertificateDeploymentService::class);
        $deployment->shouldReceive('deploy')
            ->once()
            ->with(Mockery::on(fn (Certificate $candidate): bool =>
                $candidate->is($certificate)
            ))
            ->andReturn($certificate);

        $this->instance(CertificateDeploymentService::class, $deployment);

        $this->actingAs($user)
            ->from('/administration/certificates')
            ->post(route('admin.certificates.deploy', $certificate))
            ->assertRedirect('/administration/certificates')
            ->assertSessionHas('success', 'SSL certificate installed successfully.');
    }

    public function test_deployment_failure_redirects_back_with_an_error(): void
    {
        $certificate = $this->makeCertificate();
        $user = User::factory()->createQuietly(['role_id' => 1]);
        $message = 'Certificate deployment failed. The currently active certificate was not changed.';

        $deployment = Mockery::mock(CertificateDeploymentService::class);
        $deployment->shouldReceive('deploy')
            ->once()
            ->with(Mockery::on(fn (Certificate $candidate): bool =>
                $candidate->is($certificate)
            ))
            ->andThrow(new RuntimeException($message));

        $this->instance(CertificateDeploymentService::class, $deployment);

        $this->actingAs($user)
            ->from('/administration/certificates')
            ->post(route('admin.certificates.deploy', $certificate))
            ->assertRedirect('/administration/certificates')
            ->assertSessionHasErrors([
                'certificate' => $message,
            ]);
    }

    private function makeCertificate(): Certificate
    {
        $profile = CertificateProfile::firstOrCreate(
            ['identifier' => 'tech-bench-web'],
            [
                'name' => 'Tech Bench Web',
                'consumer' => 'nginx',
            ],
        );

        return Certificate::create([
            'profile_id' => $profile->profile_id,
            'source' => 'manual',
            'status' => 'valid',
            'common_name' => 'portal.example.test',
            'certificate_path' => 'certificates/test/certificate.crt',
            'private_key_path' => 'certificates/test/private.key.enc',
        ]);
    }
}
