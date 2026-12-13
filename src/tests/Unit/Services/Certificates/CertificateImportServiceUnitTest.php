<?php

namespace Tests\Unit\Services\Certificates;

use App\Enums\CertificateRequestStatus;
use App\Models\CertificateProfile;
use App\Models\CertificateRequest;
use App\Services\Certificates\CertificateImportService;
use App\Services\Certificates\CertificateParser;
use App\Services\Certificates\CertificateValidationResult;
use App\Services\Certificates\CertificateValidator;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Tests\TestCase;

class CertificateImportServiceUnitTest extends TestCase
{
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
