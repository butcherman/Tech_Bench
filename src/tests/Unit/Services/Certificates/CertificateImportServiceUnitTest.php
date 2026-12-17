<?php

namespace Tests\Unit\Services\Certificates;

use App\Enums\CertificateRequestStatus;
use App\Enums\CertificateSource;
use App\Enums\CertificateStatus;
use App\Models\Certificate;
use App\Models\CertificateEvent;
use App\Models\CertificateProfile;
use App\Models\CertificateRequest;
use App\Services\Certificates\CertificateImportService;
use App\Services\Certificates\CertificateParser;
use App\Services\Certificates\CertificateValidationResult;
use App\Services\Certificates\CertificateValidator;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Tests\TestCase;

class CertificateImportServiceUnitTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_returns_the_existing_certificate_when_the_same_acme_attempt_replays_fulfillment(): void
    {
        $profile = CertificateProfile::firstOrCreate(
            ['identifier' => 'tech-bench-web'],
            ['name' => 'Tech Bench Web', 'consumer' => 'nginx'],
        );

        $request = CertificateRequest::create([
            'profile_id' => $profile->profile_id,
            'status' => CertificateRequestStatus::Fulfilled,
            'key_algorithm' => 'rsa',
            'key_size' => 2048,
            'common_name' => 'portal.example.test',
            'subject' => ['commonName' => 'portal.example.test'],
            'sans' => ['portal.example.test'],
            'csr_path' => 'certificate-requests/test/request.csr',
            'private_key_path' => 'certificate-requests/test/private.key.enc',
            'requested_at' => now(),
            'completed_at' => now(),
        ]);

        $certificate = Certificate::create([
            'profile_id' => $profile->profile_id,
            'source' => CertificateSource::Csr,
            'status' => CertificateStatus::Valid,
            'common_name' => 'portal.example.test',
            'subject' => ['CN' => 'portal.example.test'],
            'sans' => ['portal.example.test'],
            'certificate_path' => 'certificates/test/certificate.crt',
            'private_key_path' => 'certificates/test/private.key.enc',
        ]);

        $profile->events()->create([
            'certificate_id' => $certificate->certificate_id,
            'request_id' => $request->request_id,
            'event_type' => 'certificate_request.fulfilled',
            'status' => 'success',
            'message' => 'Issued certificate imported.',
            'metadata' => ['acme_attempt_id' => 73],
        ]);

        $result = app(CertificateImportService::class)->fulfillRequest(
            $request,
            'certificate-pem-is-not-needed-for-a-replay',
            acmeAttemptId: 73,
        );

        $this->assertSame($certificate->certificate_id, $result->certificate_id);
        $this->assertDatabaseCount('certificates', 1);
        $this->assertDatabaseCount('certificate_events', 1);
    }

    public function test_it_does_not_allow_a_different_acme_attempt_to_reuse_a_fulfilled_request(): void
    {
        $profile = CertificateProfile::firstOrCreate(
            ['identifier' => 'tech-bench-web'],
            ['name' => 'Tech Bench Web', 'consumer' => 'nginx'],
        );

        $request = CertificateRequest::create([
            'profile_id' => $profile->profile_id,
            'status' => CertificateRequestStatus::Fulfilled,
            'key_algorithm' => 'rsa',
            'key_size' => 2048,
            'common_name' => 'portal.example.test',
            'subject' => ['commonName' => 'portal.example.test'],
            'sans' => ['portal.example.test'],
            'csr_path' => 'certificate-requests/test/request.csr',
            'private_key_path' => 'certificate-requests/test/private.key.enc',
            'requested_at' => now(),
            'completed_at' => now(),
        ]);

        $certificate = Certificate::create([
            'profile_id' => $profile->profile_id,
            'source' => CertificateSource::Csr,
            'status' => CertificateStatus::Valid,
            'common_name' => 'portal.example.test',
            'subject' => ['CN' => 'portal.example.test'],
            'sans' => ['portal.example.test'],
            'certificate_path' => 'certificates/test/certificate.crt',
            'private_key_path' => 'certificates/test/private.key.enc',
        ]);

        $profile->events()->create([
            'certificate_id' => $certificate->certificate_id,
            'request_id' => $request->request_id,
            'event_type' => 'certificate_request.fulfilled',
            'status' => 'success',
            'message' => 'Issued certificate imported.',
            'metadata' => ['acme_attempt_id' => 73],
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Only pending certificate requests can be fulfilled.');

        app(CertificateImportService::class)->fulfillRequest(
            $request,
            'certificate-pem',
            acmeAttemptId: 74,
        );
    }

    public function test_it_rejects_an_issued_certificate_that_does_not_cover_every_requested_name(): void
    {
        Storage::fake('security');

        $profile = CertificateProfile::firstOrCreate(
            ['identifier' => 'tech-bench-web'],
            [
                'name' => 'Tech Bench Web',
                'consumer' => 'nginx',
            ],
        );

        $request = CertificateRequest::create([
            'profile_id' => $profile->profile_id,
            'status' => CertificateRequestStatus::Pending,
            'key_algorithm' => 'rsa',
            'key_size' => 2048,
            'common_name' => 'portal.example.test',
            'subject' => ['commonName' => 'portal.example.test'],
            'sans' => ['portal.example.test', 'www.example.test'],
            'csr_path' => 'certificate-requests/test/request.csr',
            'private_key_path' => 'certificate-requests/test/private.key.enc',
            'requested_at' => now(),
        ]);

        $privateKey = openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
            'private_key_bits' => 2048,
        ]);
        openssl_pkey_export($privateKey, $privateKeyPem);

        Storage::disk('security')->put(
            $request->private_key_path,
            Crypt::encryptString($privateKeyPem)
        );

        $this->mock(CertificateParser::class, function ($mock): void {
            $mock->shouldReceive('parse')->once()->andReturn([
                'leaf_pem' => 'leaf-pem',
                'chain_pem' => '',
                'leaf_certificate' => new \stdClass,
                'leaf_details' => [],
                'chain_certificates' => [],
                'chain_details' => [],
            ]);
        });

        $this->mock(CertificateValidator::class, function ($mock): void {
            $mock->shouldReceive('validate')->once()->andReturn(
                new CertificateValidationResult([], [
                    'common_name' => 'portal.example.test',
                    'sans' => ['portal.example.test'],
                    'subject' => ['CN' => 'portal.example.test'],
                    'issuer' => ['CN' => 'Test CA'],
                    'serial_number' => '01',
                    'fingerprint' => 'fingerprint',
                    'signature_algorithm' => 'sha256WithRSAEncryption',
                    'not_before' => now()->toIso8601String(),
                    'expires_at' => now()->addDays(30)->toIso8601String(),
                ])
            );
        });

        try {
            app(CertificateImportService::class)->fulfillRequest(
                $request,
                'issued-certificate-pem'
            );

            $this->fail('The issued certificate should not fulfil a request when a requested SAN is missing.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('www.example.test', $exception->getMessage());
        }

        $this->assertSame(CertificateRequestStatus::Pending, $request->fresh()->status);
        $this->assertDatabaseCount('certificates', 0);
    }
}
