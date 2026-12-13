<?php

namespace Tests\Feature\Admin;

use App\Enums\CertificateRequestStatus;
use App\Models\Certificate;
use App\Models\CertificateProfile;
use App\Models\CertificateRequest;
use App\Models\User;
use App\Services\Certificates\CertificateImportService;
use InvalidArgumentException;
use Tests\TestCase;

class FulfillCertificateRequestControllerTest extends TestCase
{
    public function test_fulfil_guest(): void
    {
        $this->post(route('admin.certificates.requests.fulfill', 1), [
            'certificate' => 'issued-certificate',
        ])->assertRedirect(route('login'));

        $this->assertGuest();
    }

    public function test_fulfil_without_app_settings_permission_is_forbidden(): void
    {
        $user = User::factory()->createQuietly(['role_id' => 4]);
        $certificateRequest = $this->createPendingRequest();

        $this->actingAs($user)
            ->post(route('admin.certificates.requests.fulfill', $certificateRequest->request_id), [
                'certificate' => 'issued-certificate',
            ])
            ->assertForbidden();
    }

    public function test_fulfil_passes_the_issued_material_to_the_import_service(): void
    {
        $user = User::factory()->createQuietly(['role_id' => 1]);
        $certificateRequest = $this->createPendingRequest();
        $payload = [
            'certificate' => 'issued-certificate-pem',
            'intermediate_chain' => 'intermediate-chain-pem',
            'trusted_ca_bundle' => 'trusted-root-pem',
        ];

        $this->mock(CertificateImportService::class, function ($mock) use ($certificateRequest, $payload): void {
            $mock->shouldReceive('fulfillRequest')
                ->once()
                ->withArgs(fn ($actualRequest, string $certificate, ?string $chain, ?string $roots): bool =>
                    $actualRequest->is($certificateRequest)
                    && $certificate === $payload['certificate']
                    && $chain === $payload['intermediate_chain']
                    && $roots === $payload['trusted_ca_bundle']
                )
                ->andReturn(new Certificate);
        });

        $this->actingAs($user)
            ->post(route('admin.certificates.requests.fulfill', $certificateRequest->request_id), $payload)
            ->assertRedirect(route('admin.certificates.index'))
            ->assertSessionHas('success');
    }

    public function test_fulfil_returns_a_validation_error_when_the_issued_certificate_is_rejected(): void
    {
        $user = User::factory()->createQuietly(['role_id' => 1]);
        $certificateRequest = $this->createPendingRequest();

        $this->mock(CertificateImportService::class, function ($mock): void {
            $mock->shouldReceive('fulfillRequest')
                ->once()
                ->andThrow(new InvalidArgumentException('The issued certificate does not match the pending CSR.'));
        });

        $this->actingAs($user)
            ->post(route('admin.certificates.requests.fulfill', $certificateRequest->request_id), [
                'certificate' => 'invalid-certificate',
            ])
            ->assertSessionHasErrorsIn('fulfillment_error', ['certificate']);
    }

    public function test_a_completed_request_cannot_be_fulfilled_again(): void
    {
        $user = User::factory()->createQuietly(['role_id' => 1]);
        $certificateRequest = $this->createPendingRequest([
            'status' => CertificateRequestStatus::Fulfilled,
        ]);

        $service = $this->mock(CertificateImportService::class);
        $service->shouldNotReceive('fulfillRequest');

        $this->actingAs($user)
            ->post(route('admin.certificates.requests.fulfill', $certificateRequest->request_id), [
                'certificate' => 'issued-certificate',
            ])
            ->assertSessionHasErrorsIn('fulfillment_error', ['certificate']);
    }

    private function createPendingRequest(array $overrides = []): CertificateRequest
    {
        $profile = CertificateProfile::firstOrCreate(
            ['identifier' => 'tech-bench-web'],
            ['name' => 'Tech Bench Web', 'consumer' => 'nginx'],
        );

        return CertificateRequest::create(array_merge([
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
        ], $overrides));
    }
}
