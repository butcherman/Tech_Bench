<?php

namespace Tests\Unit\Services\Certificates;

use App\Enums\CertificateSource;
use App\Enums\CertificateStatus;
use App\Models\Certificate;
use App\Models\CertificateProfile;
use App\Services\Certificates\CertificateDeploymentService;
use App\Services\Certificates\SidecarCertificateClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class CertificateDeploymentServiceUnitTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_deploys_and_activates_a_valid_certificate_and_supersedes_the_previous_one(): void
    {
        Storage::fake('security');

        $profile = CertificateProfile::firstOrCreate(
            ['identifier' => 'tech-bench-web'],
            [
                'name' => 'Tech Bench Web',
                'consumer' => 'nginx',
            ],
        );

        $previous = $this->makeCertificate($profile, CertificateStatus::Active, 'old');
        $certificate = $this->makeCertificate($profile, CertificateStatus::Valid, 'new');

        $sidecar = Mockery::mock(SidecarCertificateClient::class);
        $sidecar->shouldReceive('install')
            ->once()
            ->with('certificate-new', 'private-key-new', 'chain-new')
            ->andReturn(['target' => 'tech-bench-web', 'status' => 'installed']);

        $deployed = (new CertificateDeploymentService($sidecar))->deploy($certificate);

        $this->assertSame(CertificateStatus::Active, $deployed->status);
        $this->assertNotNull($deployed->installed_at);
        $this->assertNotNull($deployed->activated_at);
        $this->assertSame(CertificateStatus::Superseded, $previous->fresh()->status);
        $this->assertNotNull($previous->fresh()->deactivated_at);

        $this->assertDatabaseHas('certificate_events', [
            'certificate_id' => $certificate->certificate_id,
            'event_type' => 'certificate.deployed',
            'status' => 'success',
        ]);
    }

    public function test_it_leaves_the_existing_active_certificate_unchanged_when_sidecar_fails(): void
    {
        Storage::fake('security');

        $profile = CertificateProfile::firstOrCreate(
            ['identifier' => 'tech-bench-web'],
            [
                'name' => 'Tech Bench Web',
                'consumer' => 'nginx',
            ],
        );

        $previous = $this->makeCertificate($profile, CertificateStatus::Active, 'old');
        $certificate = $this->makeCertificate($profile, CertificateStatus::Valid, 'new');

        $sidecar = Mockery::mock(SidecarCertificateClient::class);
        $sidecar->shouldReceive('install')
            ->once()
            ->andThrow(new RuntimeException('Sidecar unavailable'));

        try {
            (new CertificateDeploymentService($sidecar))->deploy($certificate);
            $this->fail('Deployment should fail when Sidecar rejects the installation.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('currently active certificate was not changed', $exception->getMessage());
        }

        $this->assertSame(CertificateStatus::Active, $previous->fresh()->status);
        $this->assertSame(CertificateStatus::Valid, $certificate->fresh()->status);
        $this->assertDatabaseHas('certificate_events', [
            'certificate_id' => $certificate->certificate_id,
            'event_type' => 'certificate.deployment_failed',
            'status' => 'failed',
        ]);
    }

    public function test_it_rejects_certificates_that_are_not_in_valid_status_without_calling_sidecar(): void
    {
        Storage::fake('security');

        $profile = CertificateProfile::firstOrCreate(
            ['identifier' => 'tech-bench-web'],
            ['name' => 'Tech Bench Web', 'consumer' => 'nginx'],
        );
        $previous = $this->makeCertificate($profile, CertificateStatus::Active, 'old');

        $sidecar = Mockery::mock(SidecarCertificateClient::class);
        $sidecar->shouldNotReceive('install');

        $deployment = new CertificateDeploymentService($sidecar);

        foreach ([
            CertificateStatus::Pending,
            CertificateStatus::Active,
            CertificateStatus::Expired,
            CertificateStatus::Revoked,
            CertificateStatus::Failed,
            CertificateStatus::Superseded,
        ] as $index => $status) {
            $candidate = $this->makeCertificate($profile, $status, 'rejected-'.$index);

            try {
                $deployment->deploy($candidate);
                $this->fail("A {$status->value} certificate must not be deployed.");
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('Only validated certificates can be deployed', $exception->getMessage());
            }

            $this->assertSame($status, $candidate->fresh()->status);
        }

        $this->assertSame(CertificateStatus::Active, $previous->fresh()->status);
    }

    public function test_it_rejects_valid_status_certificates_outside_their_validity_period(): void
    {
        Storage::fake('security');

        $profile = CertificateProfile::firstOrCreate(
            ['identifier' => 'tech-bench-web'],
            ['name' => 'Tech Bench Web', 'consumer' => 'nginx'],
        );
        $previous = $this->makeCertificate($profile, CertificateStatus::Active, 'old');

        $expired = $this->makeCertificate($profile, CertificateStatus::Valid, 'expired');
        $expired->forceFill(['expires_at' => now()->subSecond()])->save();

        $notYetValid = $this->makeCertificate($profile, CertificateStatus::Valid, 'future');
        $notYetValid->forceFill(['not_before' => now()->addSecond()])->save();

        $sidecar = Mockery::mock(SidecarCertificateClient::class);
        $sidecar->shouldNotReceive('install');

        $deployment = new CertificateDeploymentService($sidecar);

        foreach ([$expired, $notYetValid] as $candidate) {
            try {
                $deployment->deploy($candidate);
                $this->fail('A certificate outside its validity period must not be deployed.');
            } catch (RuntimeException $exception) {
                $this->assertSame('The certificate is not currently within its validity period.', $exception->getMessage());
            }

            $this->assertSame(CertificateStatus::Valid, $candidate->fresh()->status);
        }

        $this->assertSame(CertificateStatus::Active, $previous->fresh()->status);
    }

    private function makeCertificate(CertificateProfile $profile, CertificateStatus $status, string $suffix): Certificate
    {
        $certificatePath = "certificates/{$suffix}/certificate.crt";
        $privateKeyPath = "certificates/{$suffix}/private.key.enc";
        $chainPath = "certificates/{$suffix}/intermediate.crt";

        Storage::disk('security')->put($certificatePath, "certificate-{$suffix}");
        Storage::disk('security')->put($privateKeyPath, Crypt::encryptString("private-key-{$suffix}"));
        Storage::disk('security')->put($chainPath, "chain-{$suffix}");

        return Certificate::create([
            'profile_id' => $profile->profile_id,
            'source' => CertificateSource::Manual,
            'status' => $status,
            'common_name' => 'portal.example.test',
            'sans' => ['portal.example.test'],
            'fingerprint' => "fingerprint-{$suffix}",
            'not_before' => now()->subDay(),
            'expires_at' => now()->addDays(30),
            'certificate_path' => $certificatePath,
            'chain_path' => $chainPath,
            'private_key_path' => $privateKeyPath,
        ]);
    }
}
