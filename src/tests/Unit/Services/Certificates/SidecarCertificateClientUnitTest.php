<?php

namespace Tests\Unit\Services\Certificates;

use App\Services\Certificates\SidecarCertificateClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class SidecarCertificateClientUnitTest extends TestCase
{
    private string $certificate;
    private string $fingerprint;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'certificate-management.sidecar.url' => 'http://dockerManager:8080',
            'certificate-management.sidecar.api_key' => 'test-sidecar-api-key',
            'certificate-management.sidecar.connect_timeout' => 5,
            'certificate-management.sidecar.timeout' => 90,
        ]);

        $key = openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
            'private_key_bits' => 2048,
        ]);
        $csr = openssl_csr_new(['commonName' => 'portal.example.test'], $key);
        $signed = openssl_csr_sign($csr, null, $key, 30);
        $certificatePem = '';
        openssl_x509_export($signed, $certificatePem);
        $this->certificate = $certificatePem;
        $this->fingerprint = strtolower(openssl_x509_fingerprint($signed, 'sha256'));
    }

    public function test_it_sends_certificate_material_and_requires_the_matching_verified_fingerprint(): void
    {
        Http::fake([
            '*' => Http::response([
                'target' => 'tech-bench-web',
                'status' => 'installed',
                'fingerprint' => $this->fingerprint,
            ]),
        ]);

        $result = app(SidecarCertificateClient::class)->install(
            certificate: $this->certificate,
            privateKey: 'private-key-pem',
            chain: 'intermediate-pem',
        );

        $this->assertSame([
            'target' => 'tech-bench-web',
            'status' => 'installed',
            'fingerprint' => $this->fingerprint,
        ], $result);

        Http::assertSent(fn (Request $request): bool =>
            strtolower($request->url()) === 'http://dockermanager:8080/api/certificates/tech-bench-web/install'
            && $request->hasHeader('Authorization', 'Bearer test-sidecar-api-key')
            && $request['certificate'] === $this->certificate
            && $request['private_key'] === 'private-key-pem'
            && $request['chain'] === 'intermediate-pem'
        );
    }

    public function test_it_rejects_a_sidecar_fingerprint_that_does_not_match_the_requested_certificate(): void
    {
        Http::fake([
            '*' => Http::response([
                'target' => 'tech-bench-web',
                'status' => 'installed',
                'fingerprint' => str_repeat('a', 64),
            ]),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('unexpected deployment response');

        app(SidecarCertificateClient::class)->install($this->certificate, 'private-key-pem');
    }

    public function test_it_rejects_a_sidecar_response_without_a_fingerprint(): void
    {
        Http::fake([
            '*' => Http::response([
                'target' => 'tech-bench-web',
                'status' => 'installed',
            ]),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('unexpected deployment response');

        app(SidecarCertificateClient::class)->install($this->certificate, 'private-key-pem');
    }

    public function test_it_rejects_an_unsuccessful_sidecar_response(): void
    {
        Http::fake([
            '*' => Http::response(['message' => 'Unauthenticated.'], 401),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('HTTP 401');

        app(SidecarCertificateClient::class)->install($this->certificate, 'private-key-pem');
    }

    public function test_it_rejects_an_unexpected_sidecar_target_or_status(): void
    {
        Http::fake([
            '*' => Http::response([
                'target' => 'another-target',
                'status' => 'installed',
                'fingerprint' => $this->fingerprint,
            ]),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('unexpected deployment response');

        app(SidecarCertificateClient::class)->install($this->certificate, 'private-key-pem');
    }


    public function test_it_returns_the_live_nginx_certificate_fingerprint(): void
    {
        Http::fake([
            '*' => Http::response([
                'target' => 'tech-bench-web',
                'fingerprint' => $this->fingerprint,
            ]),
        ]);

        $result = app(SidecarCertificateClient::class)->liveFingerprint('portal.example.test');

        $this->assertSame($this->fingerprint, $result);
        Http::assertSent(fn (Request $request): bool =>
            strtolower($request->url()) === 'http://dockermanager:8080/api/certificates/tech-bench-web/fingerprint?server_name=portal.example.test'
            && $request->hasHeader('Authorization', 'Bearer test-sidecar-api-key')
        );
    }

    public function test_it_rejects_invalid_live_verification_hostnames_without_calling_sidecar(): void
    {
        Http::fake();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('verification hostname is invalid');

        app(SidecarCertificateClient::class)->liveFingerprint('https://attacker.example.test/path');

        Http::assertNothingSent();
    }

    public function test_it_rejects_an_unexpected_live_fingerprint_response(): void
    {
        Http::fake([
            '*' => Http::response([
                'target' => 'another-target',
                'fingerprint' => str_repeat('a', 64),
            ]),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('unexpected live-certificate response');

        app(SidecarCertificateClient::class)->liveFingerprint('portal.example.test');
    }

    public function test_it_requires_a_configured_api_key(): void
    {
        config(['certificate-management.sidecar.api_key' => null]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('API key is not configured');

        app(SidecarCertificateClient::class)->install($this->certificate, 'private-key-pem');
    }
}
