<?php

namespace Tests\Unit\Services\Certificates;

use App\Enums\CertificateKeyAlgorithm;
use App\Enums\CertificateRequestStatus;
use App\Models\CertificateProfile;
use App\Services\Certificates\CertificateCsrService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Tests\TestCase;

class CertificateCsrServiceUnitTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('security');
    }

    public function test_it_creates_a_rsa_csr_and_stores_its_private_key_encrypted(): void
    {
        $profile = CertificateProfile::firstOrCreate(
            ['identifier' => 'tech-bench-web'],
            [
                'name' => 'Tech Bench Web',
                'consumer' => 'nginx',
            ],
        );

        $request = app(CertificateCsrService::class)->create($profile, [
            'common_name' => 'portal.example.com',
            'sans' => ['portal.example.com', '*.portal.example.com'],
            'subject' => ['organizationName' => 'Example Company'],
            'key_algorithm' => CertificateKeyAlgorithm::Rsa->value,
            'key_size' => 2048,
        ]);

        $disk = Storage::disk('security');
        $this->assertSame(CertificateRequestStatus::Pending, $request->status);
        $this->assertSame(CertificateKeyAlgorithm::Rsa, $request->key_algorithm);
        $this->assertTrue($disk->exists($request->csr_path));
        $this->assertTrue($disk->exists($request->private_key_path));

        $csrPem = $disk->get($request->csr_path);
        $encryptedKey = $disk->get($request->private_key_path);
        $this->assertStringContainsString('BEGIN CERTIFICATE REQUEST', $csrPem);
        $this->assertStringNotContainsString('BEGIN PRIVATE KEY', $encryptedKey);

        $privateKeyPem = Crypt::decryptString($encryptedKey);
        $privateKey = openssl_pkey_get_private($privateKeyPem);
        $csrPublicKey = openssl_csr_get_public_key($csrPem);

        $this->assertNotFalse($privateKey);
        $this->assertNotFalse($csrPublicKey);
        $this->assertSame(
            openssl_pkey_get_details($privateKey)['key'],
            openssl_pkey_get_details($csrPublicKey)['key']
        );
        $this->assertSame(['portal.example.com', '*.portal.example.com'], $request->sans);
    }

    public function test_it_creates_an_ecdsa_p256_csr(): void
    {
        $profile = CertificateProfile::firstOrCreate(
            ['identifier' => 'tech-bench-web'],
            [
                'name' => 'Tech Bench Web',
                'consumer' => 'nginx',
            ],
        );

        $request = app(CertificateCsrService::class)->create($profile, [
            'common_name' => 'portal.example.com',
            'sans' => ['portal.example.com'],
            'key_algorithm' => CertificateKeyAlgorithm::Ecdsa->value,
        ]);

        $privateKeyPem = Crypt::decryptString(Storage::disk('security')->get($request->private_key_path));
        $details = openssl_pkey_get_details(openssl_pkey_get_private($privateKeyPem));

        $this->assertSame(OPENSSL_KEYTYPE_EC, $details['type']);
        $this->assertSame('prime256v1', $details['ec']['curve_name']);
    }

    public function test_it_rejects_an_invalid_san_before_generating_files(): void
    {
        $profile = CertificateProfile::firstOrCreate(
            ['identifier' => 'tech-bench-web'],
            [
                'name' => 'Tech Bench Web',
                'consumer' => 'nginx',
            ],
        );

        $this->expectException(InvalidArgumentException::class);

        app(CertificateCsrService::class)->create($profile, [
            'common_name' => 'portal.example.com',
            'sans' => ['portal.example.com', "example.com\nDNS.2 = attacker.example"],
            'key_algorithm' => CertificateKeyAlgorithm::Rsa->value,
        ]);
    }

    public function test_it_rejects_unsupported_rsa_key_sizes(): void
    {
        $profile = CertificateProfile::firstOrCreate(
            ['identifier' => 'tech-bench-web'],
            [
                'name' => 'Tech Bench Web',
                'consumer' => 'nginx',
            ],
        );

        $this->expectException(InvalidArgumentException::class);

        app(CertificateCsrService::class)->create($profile, [
            'common_name' => 'portal.example.com',
            'sans' => ['portal.example.com'],
            'key_algorithm' => CertificateKeyAlgorithm::Rsa->value,
            'key_size' => 1024,
        ]);
    }
}
