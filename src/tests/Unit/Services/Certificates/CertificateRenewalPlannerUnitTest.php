<?php

namespace Tests\Unit\Services\Certificates;

use App\Enums\CertificateSource;
use App\Enums\CertificateStatus;
use App\Models\Certificate;
use App\Models\CertificateProfile;
use App\Services\Certificates\CertificateRenewalPlanner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CertificateRenewalPlannerUnitTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('security');
        config(['certificate-management.renewal.window_days' => 30]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_it_creates_a_renewal_csr_for_an_eligible_active_certificate(): void
    {
        $now = Carbon::parse('2026-12-14 09:00:00');
        Carbon::setTestNow($now);
        $certificate = $this->makeCertificate($now->copy()->addDays(20));

        $result = app(CertificateRenewalPlanner::class)->plan();

        $this->assertSame(['created' => 1, 'skipped' => 0], $result);
        $request = $certificate->renewalRequests()->firstOrFail();

        $this->assertSame($certificate->certificate_id, $request->renewal_of_certificate_id);
        $this->assertSame($certificate->common_name, $request->common_name);
        $this->assertSame($certificate->sans, $request->sans);
        $this->assertSame('Example Company', $request->subject['organizationName']);
        $this->assertSame('rsa', $request->key_algorithm->value);
        $this->assertSame('pending', $request->status->value);
        $this->assertDatabaseHas('certificate_events', [
            'certificate_id' => $certificate->certificate_id,
            'request_id' => $request->request_id,
            'event_type' => 'certificate.renewal_requested',
        ]);
        $this->assertSame(CertificateStatus::Active, $certificate->fresh()->status);
    }

    public function test_it_does_not_create_a_renewal_request_when_renewal_is_disabled(): void
    {
        $now = Carbon::parse('2026-12-14 09:00:00');
        Carbon::setTestNow($now);
        $certificate = $this->makeCertificate($now->copy()->addDays(10), renewalEnabled: false);

        $result = app(CertificateRenewalPlanner::class)->plan();

        $this->assertSame(['created' => 0, 'skipped' => 0], $result);
        $this->assertDatabaseCount('certificate_requests', 0);
        $this->assertSame(CertificateStatus::Active, $certificate->fresh()->status);
    }

    public function test_it_does_not_renew_certificates_from_other_sources(): void
    {
        $now = Carbon::parse('2026-12-14 09:00:00');
        Carbon::setTestNow($now);
        $certificate = $this->makeCertificate(
            $now->copy()->addDays(10),
            source: CertificateSource::Manual,
        );

        $result = app(CertificateRenewalPlanner::class)->plan();

        $this->assertSame(['created' => 0, 'skipped' => 0], $result);
        $this->assertDatabaseCount('certificate_requests', 0);
        $this->assertSame(CertificateStatus::Active, $certificate->fresh()->status);
    }

    public function test_it_ignores_certificates_outside_the_renewal_window(): void
    {
        $now = Carbon::parse('2026-12-14 09:00:00');
        Carbon::setTestNow($now);
        $certificate = $this->makeCertificate($now->copy()->addDays(31));

        $result = app(CertificateRenewalPlanner::class)->plan();

        $this->assertSame(['created' => 0, 'skipped' => 0], $result);
        $this->assertDatabaseCount('certificate_requests', 0);
        $this->assertSame(CertificateStatus::Active, $certificate->fresh()->status);
    }

    public function test_it_does_not_create_duplicate_pending_renewal_requests(): void
    {
        $now = Carbon::parse('2026-12-14 09:00:00');
        Carbon::setTestNow($now);
        $certificate = $this->makeCertificate($now->copy()->addDays(10));

        $planner = app(CertificateRenewalPlanner::class);

        $this->assertSame(['created' => 1, 'skipped' => 0], $planner->plan());
        $this->assertSame(['created' => 0, 'skipped' => 1], $planner->plan());
        $this->assertSame(1, $certificate->renewalRequests()->count());
        $this->assertDatabaseCount('certificate_events', 1);
    }

    public function test_it_marks_wildcard_renewals_as_requiring_dns_validation(): void
    {
        $now = Carbon::parse('2026-12-14 09:00:00');
        Carbon::setTestNow($now);
        $certificate = $this->makeCertificate($now->copy()->addDays(10), sans: ['portal.example.test', '*.example.test']);

        app(CertificateRenewalPlanner::class)->plan();

        $event = $certificate->events()->where('event_type', 'certificate.renewal_requested')->firstOrFail();

        $this->assertSame('dns-01', $event->metadata['challenge_type']);
        $this->assertTrue($event->metadata['customer_action_required']);
    }

    private function makeCertificate(
        Carbon $expiresAt,
        bool $renewalEnabled = true,
        array $sans = ['portal.example.test'],
        CertificateSource $source = CertificateSource::LetsEncrypt,
    ): Certificate {
        $profile = CertificateProfile::firstOrCreate(
            ['identifier' => 'tech-bench-web'],
            ['name' => 'Tech Bench Web', 'consumer' => 'nginx'],
        );
        $profile->update(['renewal_enabled' => $renewalEnabled]);

        $privateKey = openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
            'private_key_bits' => 2048,
        ]);
        $csr = openssl_csr_new(['commonName' => 'portal.example.test', 'organizationName' => 'Example Company'], $privateKey);
        $x509 = openssl_csr_sign($csr, null, $privateKey, 30);
        openssl_x509_export($x509, $certificatePem);

        $path = 'certificates/test/certificate.crt';
        Storage::disk('security')->put($path, $certificatePem);

        return Certificate::create([
            'profile_id' => $profile->profile_id,
            'source' => $source,
            'status' => CertificateStatus::Active,
            'common_name' => 'portal.example.test',
            'subject' => ['CN' => 'portal.example.test', 'O' => 'Example Company'],
            'sans' => $sans,
            'fingerprint' => 'fingerprint-'.uniqid(),
            'not_before' => now()->subDay(),
            'expires_at' => $expiresAt,
            'certificate_path' => $path,
            'chain_path' => null,
            'private_key_path' => 'certificates/test/private.key.enc',
        ]);
    }
}
