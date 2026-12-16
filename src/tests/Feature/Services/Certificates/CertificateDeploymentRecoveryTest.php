<?php

namespace Tests\Feature\Services\Certificates;

use App\Enums\CertificateSource;
use App\Enums\CertificateStatus;
use App\Models\Certificate;
use App\Models\CertificateProfile;
use App\Services\Certificates\CertificateDeploymentReconciler;
use App\Services\Certificates\CertificateDeploymentService;
use App\Services\Certificates\SidecarCertificateClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class CertificateDeploymentRecoveryTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_reconciles_when_sidecar_installs_but_database_activation_fails(): void
    {
        Storage::fake('security');

        $profile = CertificateProfile::firstOrCreate(
            ['identifier' => 'tech-bench-web'],
            ['name' => 'Tech Bench Web', 'consumer' => 'nginx'],
        );

        $previous = $this->makeCertificate($profile, CertificateStatus::Active, 'old');
        $candidate = $this->makeCertificate($profile, CertificateStatus::Valid, 'new');

        $sidecar = Mockery::mock(SidecarCertificateClient::class);
        $sidecar->shouldReceive('install')
            ->once()
            ->with('certificate-new', 'private-key-new', 'chain-new')
            ->andReturn([
                'target' => 'tech-bench-web',
                'status' => 'installed',
                'fingerprint' => str_repeat('b', 64),
            ]);
        $sidecar->shouldReceive('liveFingerprint')
            ->once()
            ->with('portal.example.test')
            ->andReturn(str_repeat('b', 64));
        $this->instance(SidecarCertificateClient::class, $sidecar);

        // Simulate a database/model persistence failure after Sidecar has
        // successfully installed the replacement. The one-shot failure allows
        // the subsequent reconciliation write to complete normally.
        $candidateId = $candidate->certificate_id;
        $failActivationOnce = true;

        Certificate::saving(function (Certificate $model) use ($candidateId, &$failActivationOnce): void {
            if (
                $failActivationOnce &&
                $model->certificate_id === $candidateId &&
                $model->status === CertificateStatus::Active
            ) {
                $failActivationOnce = false;

                throw new RuntimeException('Synthetic activation persistence failure.');
            }
        });

        try {
            app(CertificateDeploymentService::class)->deploy($candidate);

            $this->fail('Deployment should report a synchronization failure.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Reconciliation is required', $exception->getMessage());
        }

        // The database transaction rolled back, while Sidecar has installed
        // the new certificate. The old DB state remains intact until verified.
        $this->assertSame(CertificateStatus::Active, $previous->fresh()->status);
        $this->assertSame(CertificateStatus::Valid, $candidate->fresh()->status);

        $failureEvent = $profile->events()
            ->where('event_type', 'certificate.deployment_state_sync_failed')
            ->first();

        $this->assertNotNull($failureEvent);
        $this->assertSame($candidate->certificate_id, $failureEvent->certificate_id);

        $result = app(CertificateDeploymentReconciler::class)->reconcile();

        $this->assertSame(['reconciled' => 1, 'pending' => 0, 'failed' => 0], $result);
        $this->assertSame(CertificateStatus::Superseded, $previous->fresh()->status);
        $this->assertSame(CertificateStatus::Active, $candidate->fresh()->status);
        $this->assertNotNull($candidate->fresh()->installed_at);
        $this->assertNotNull($candidate->fresh()->activated_at);

        $this->assertDatabaseHas('certificate_events', [
            'certificate_id' => $candidate->certificate_id,
            'event_type' => 'certificate.deployment_state_reconciled',
            'status' => 'success',
        ]);
    }

    private function makeCertificate(
        CertificateProfile $profile,
        CertificateStatus $status,
        string $suffix,
    ): Certificate {
        $certificatePath = "certificates/{$suffix}/certificate.crt";
        $privateKeyPath = "certificates/{$suffix}/private.key.enc";
        $chainPath = "certificates/{$suffix}/intermediate.crt";

        Storage::disk('security')->put($certificatePath, "certificate-{$suffix}");
        Storage::disk('security')->put(
            $privateKeyPath,
            Crypt::encryptString("private-key-{$suffix}"),
        );
        Storage::disk('security')->put($chainPath, "chain-{$suffix}");

        return Certificate::create([
            'profile_id' => $profile->profile_id,
            'source' => CertificateSource::Manual,
            'status' => $status,
            'common_name' => 'portal.example.test',
            'sans' => ['portal.example.test'],
            'fingerprint' => $suffix === 'new' ? str_repeat('b', 64) : str_repeat('a', 64),
            'not_before' => now()->subDay(),
            'expires_at' => now()->addDays(30),
            'certificate_path' => $certificatePath,
            'chain_path' => $chainPath,
            'private_key_path' => $privateKeyPath,
        ]);
    }
}
