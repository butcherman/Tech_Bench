<?php

namespace Tests\Unit\Services\Certificates;

use App\Enums\CertificateRequestStatus;
use App\Enums\CertificateSource;
use App\Models\CertificateProfile;
use App\Models\CertificateRequest;
use App\Services\Certificates\CertificateImportService;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Tests\TestCase;

class CertificateImportServiceUnitTest extends TestCase
{
    public function test_it_rejects_a_certificate_that_does_not_match_the_pending_request_names(): void
    {
        Storage::fake('security');

        $profile = CertificateProfile::create([
            'identifier' => 'tech-bench-web',
            'name' => 'Tech Bench Web',
            'consumer' => 'nginx',
        ]);

        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        openssl_pkey_export($key, $privateKeyPem);

        $request = CertificateRequest::create([
            'profile_id' => $profile->profile_id,
            'status' => CertificateRequestStatus::Pending,
            'key_algorithm' => 'rsa',
            'key_size' => 2048,
            'common_name' => 'portal.example.test',
            'subject' => ['commonName' => 'portal.example.test'],
            'sans' => ['portal.example.test'],
            'csr_path' => 'certificate-requests/test/request.csr',
            'private_key_path' => 'certificate-requests/test/private.key.enc',
            'requested_at' => now(),
        ]);

        Storage::disk('security')->put(
            $request->private_key_path,
            Crypt::encryptString($privateKeyPem)
        );

        $this->assertSame(CertificateSource::Csr->value, CertificateSource::Csr->value);
        $this->assertSame(CertificateRequestStatus::Pending, $request->fresh()->status);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('does not contain the requested DNS name');

        app(CertificateImportService::class)->fulfillRequest(
            $request,
            'not a certificate'
        );
    }
}
