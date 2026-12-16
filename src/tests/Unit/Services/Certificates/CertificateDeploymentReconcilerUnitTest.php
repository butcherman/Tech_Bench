<?php

namespace Tests\Unit\Services\Certificates;

use App\Enums\CertificateSource;
use App\Enums\CertificateStatus;
use App\Models\Certificate;
use App\Models\CertificateEvent;
use App\Models\CertificateProfile;
use App\Services\Certificates\CertificateDeploymentReconciler;
use App\Services\Certificates\SidecarCertificateClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class CertificateDeploymentReconcilerUnitTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_activates_the_certificate_when_the_live_fingerprint_matches(): void
    {
        $profile = $this->profile();
        $previous = $this->certificate($profile, CertificateStatus::Active, 'old');
        $candidate = $this->certificate($profile, CertificateStatus::Valid, 'new');
        $event = $this->failedSyncEvent($profile, $candidate);

        $sidecar = Mockery::mock(SidecarCertificateClient::class);
        $sidecar->shouldReceive('liveFingerprint')
            ->once()
            ->with('portal.example.test')
            ->andReturn(str_repeat('b', 64));
        $this->instance(SidecarCertificateClient::class, $sidecar);

        $result = app(CertificateDeploymentReconciler::class)->reconcile();

        $this->assertSame(['reconciled' => 1, 'pending' => 0, 'failed' => 0], $result);
        $this->assertSame(CertificateStatus::Superseded, $previous->fresh()->status);
        $this->assertSame(CertificateStatus::Active, $candidate->fresh()->status);
        $this->assertNotNull($candidate->fresh()->activated_at);
        $this->assertDatabaseHas('certificate_events', [
            'event_type' => 'certificate.deployment_state_reconciled',
            'certificate_id' => $candidate->certificate_id,
            'profile_id' => $profile->profile_id,
        ]);
    }

    public function test_it_does_not_change_database_state_when_the_live_fingerprint_differs(): void
    {
        $profile = $this->profile();
        $previous = $this->certificate($profile, CertificateStatus::Active, 'old');
        $candidate = $this->certificate($profile, CertificateStatus::Valid, 'new');
        $this->failedSyncEvent($profile, $candidate);

        $sidecar = Mockery::mock(SidecarCertificateClient::class);
        $sidecar->shouldReceive('liveFingerprint')
            ->once()
            ->with('portal.example.test')
            ->andReturn('some-other-fingerprint');
        $this->instance(SidecarCertificateClient::class, $sidecar);

        $result = app(CertificateDeploymentReconciler::class)->reconcile();

        $this->assertSame(['reconciled' => 0, 'pending' => 1, 'failed' => 0], $result);
        $this->assertSame(CertificateStatus::Active, $previous->fresh()->status);
        $this->assertSame(CertificateStatus::Valid, $candidate->fresh()->status);
        $this->assertDatabaseMissing('certificate_events', [
            'event_type' => 'certificate.deployment_state_reconciled',
            'certificate_id' => $candidate->certificate_id,
        ]);
    }

    public function test_it_does_not_reconcile_certificates_outside_their_validity_period(): void
    {
        $profile = $this->profile();
        $previous = $this->certificate($profile, CertificateStatus::Active, 'old');

        $expired = $this->certificate($profile, CertificateStatus::Valid, 'expired');
        $expired->forceFill(['expires_at' => now()->subSecond()])->save();
        $this->failedSyncEvent($profile, $expired);

        $notYetValid = $this->certificate($profile, CertificateStatus::Valid, 'future');
        $notYetValid->forceFill(['not_before' => now()->addSecond()])->save();
        $this->failedSyncEvent($profile, $notYetValid);

        $sidecar = Mockery::mock(SidecarCertificateClient::class);
        $sidecar->shouldNotReceive('liveFingerprint');
        $this->instance(SidecarCertificateClient::class, $sidecar);

        $result = app(CertificateDeploymentReconciler::class)->reconcile();

        $this->assertSame(['reconciled' => 0, 'pending' => 2, 'failed' => 0], $result);
        $this->assertSame(CertificateStatus::Active, $previous->fresh()->status);
        $this->assertSame(CertificateStatus::Valid, $expired->fresh()->status);
        $this->assertSame(CertificateStatus::Valid, $notYetValid->fresh()->status);
        $this->assertDatabaseMissing('certificate_events', [
            'event_type' => 'certificate.deployment_state_reconciled',
        ]);
    }

    public function test_it_does_not_process_the_same_sync_failure_twice(): void
    {
        $profile = $this->profile();
        $candidate = $this->certificate($profile, CertificateStatus::Valid, 'new');
        $event = $this->failedSyncEvent($profile, $candidate);
        $profile->events()->create([
            'certificate_id' => $candidate->certificate_id,
            'event_type' => 'certificate.deployment_state_reconciled',
            'status' => 'success',
            'metadata' => ['source_event_id' => $event->event_id],
        ]);

        $sidecar = Mockery::mock(SidecarCertificateClient::class);
        $sidecar->shouldNotReceive('liveFingerprint');
        $this->instance(SidecarCertificateClient::class, $sidecar);

        $result = app(CertificateDeploymentReconciler::class)->reconcile();

        $this->assertSame(['reconciled' => 0, 'pending' => 0, 'failed' => 0], $result);
    }

    private function profile(): CertificateProfile
    {
        return CertificateProfile::firstOrCreate(
            ['identifier' => 'tech-bench-web'],
            ['name' => 'Tech Bench Web', 'consumer' => 'nginx'],
        );
    }

    private function certificate(CertificateProfile $profile, CertificateStatus $status, string $suffix): Certificate
    {
        return Certificate::create([
            'profile_id' => $profile->profile_id,
            'source' => CertificateSource::Manual,
            'status' => $status,
            'common_name' => 'portal.example.test',
            'sans' => ['portal.example.test'],
            'fingerprint' => $suffix === 'new' ? str_repeat('b', 64) : str_repeat('a', 64),
            'not_before' => now()->subDay(),
            'expires_at' => now()->addDays(30),
            'certificate_path' => "certificates/{$suffix}/certificate.crt",
            'private_key_path' => "certificates/{$suffix}/private.key.enc",
        ]);
    }

    private function failedSyncEvent(CertificateProfile $profile, Certificate $certificate): CertificateEvent
    {
        return $profile->events()->create([
            'certificate_id' => $certificate->certificate_id,
            'event_type' => 'certificate.deployment_state_sync_failed',
            'status' => 'warning',
            'metadata' => [
                'target' => 'tech-bench-web',
                'fingerprint' => $certificate->fingerprint,
            ],
        ]);
    }
}
