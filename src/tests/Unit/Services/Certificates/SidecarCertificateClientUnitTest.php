<?php

namespace Tests\\Unit\\Services\\Certificates;

use App\\Services\\Certificates\\SidecarCertificateClient;
use Illuminate\\Http\\Client\\Request;
use Illuminate\\Support\\Facades\\Http;
use RuntimeException;
use Tests\\TestCase;

class SidecarCertificateClientUnitTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'certificate-management.sidecar.url' => 'http://dockerManager:8080',
            'certificate-management.sidecar.api_key' => 'test-sidecar-api-key',
            'certificate-management.sidecar.connect_timeout' => 5,
            'certificate-management.sidecar.timeout' => 90,
        ]);
    }

    public function test_it_sends_certificate_material_to_the_fixed_sidecar_target(): void
    {
        Http::fake([
            'http://dockerManager:8080/api/certificates/tech-bench-web/install' => Http::response([
                'target' => 'tech-bench-web',
                'status' => 'installed',
            ]),
        ]);

        $result = app(SidecarCertificateClient::class)->install(
            certificate: 'certificate-pem',
            privateKey: 'private-key-pem',
            chain: 'intermediate-pem',
        );

        $this->assertSame([
            'target' => 'tech-bench-web',
            'status' => 'installed',
        ], $result);

        Http::assertSent(fn (Request $request): bool =>
            $request->url() === 'http://dockerManager:8080/api/certificates/tech-bench-web/install'
            && $request->hasHeader('Authorization', 'Bearer test-sidecar-api-key')
            && $request['certificate'] === 'certificate-pem'
            && $request['private_key'] === 'private-key-pem'
            && $request['chain'] === 'intermediate-pem'
        );
    }

    public function test_it_rejects_an_unsuccessful_sidecar_response(): void
    {
        Http::fake([
            '*' => Http::response(['message' => 'Unauthenticated.'], 401),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('HTTP 401');

        app(SidecarCertificateClient::class)->install('certificate-pem', 'private-key-pem');
    }

    public function test_it_rejects_an_unexpected_sidecar_response(): void
    {
        Http::fake([
            '*' => Http::response([
                'target' => 'another-target',
                'status' => 'installed',
            ]),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('unexpected deployment response');

        app(SidecarCertificateClient::class)->install('certificate-pem', 'private-key-pem');
    }

    public function test_it_requires_a_configured_api_key(): void
    {
        config(['certificate-management.sidecar.api_key' => null]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('API key is not configured');

        app(SidecarCertificateClient::class)->install('certificate-pem', 'private-key-pem');
    }
}
