<?php

namespace Tests\Feature\Admin;

use App\Enums\CertificateSource;
use App\Models\Certificate;
use App\Models\CertificateProfile;
use App\Models\User;
use App\Services\Certificates\CertificateImportService;
use Tests\TestCase;

class ImportCertificateControllerTest extends TestCase
{
    public function test_import_guest(): void
    {
        $this->post(route('admin.certificates.import'))
            ->assertRedirect(route('login'));

        $this->assertGuest();
    }

    public function test_import_without_app_settings_permission_is_forbidden(): void
    {
        /** @var User $user */
        $user = User::factory()->createQuietly(['role_id' => 4]);

        $this->actingAs($user)
            ->post(route('admin.certificates.import'), $this->validPayload())
            ->assertForbidden();
    }

    public function test_import_validates_required_certificate_material(): void
    {
        /** @var User $user */
        $user = User::factory()->createQuietly(['role_id' => 1]);

        $this->actingAs($user)
            ->post(route('admin.certificates.import'), [
                'source' => 'manual',
                'certificate' => 'certificate-pem',
            ])
            ->assertSessionHasErrorsIn('form_error', ['private_key']);
    }

    public function test_import_uses_the_configured_application_hostname_and_does_not_deploy(): void
    {
        /** @var User $user */
        $user = User::factory()->createQuietly(['role_id' => 1]);
        $profile = CertificateProfile::firstOrCreate(
            ['identifier' => 'tech-bench-web'],
            [
                'name' => 'Tech Bench Web',
                'consumer' => 'nginx',
            ],
        );

        config(['app.url' => 'https://portal.example.test']);

        $payload = $this->validPayload();

        $this->mock(CertificateImportService::class, function ($mock) use ($profile, $payload): void {
            $mock->shouldReceive('importManual')
                ->once()
                ->withArgs(function (
                    $actualProfile,
                    string $hostname,
                    string $certificate,
                    string $privateKey,
                    ?string $intermediateChain,
                    ?string $trustedCaBundle,
                    CertificateSource $source
                ) use ($profile, $payload): bool {
                    return $actualProfile->is($profile)
                        && $hostname === 'portal.example.test'
                        && $certificate === $payload['certificate']
                        && $privateKey === $payload['private_key']
                        && $intermediateChain === $payload['intermediate_chain']
                        && $trustedCaBundle === $payload['trusted_ca_bundle']
                        && $source === CertificateSource::InternalCa;
                })
                ->andReturn(new Certificate);
        });

        $this->actingAs($user)
            ->post(route('admin.certificates.import'), $payload)
            ->assertRedirect(route('admin.certificates.index'))
            ->assertSessionHas('success');
    }

    public function test_import_returns_validation_errors_when_the_certificate_is_rejected(): void
    {
        /** @var User $user */
        $user = User::factory()->createQuietly(['role_id' => 1]);

        CertificateProfile::firstOrCreate(
            ['identifier' => 'tech-bench-web'],
            [
                'name' => 'Tech Bench Web',
                'consumer' => 'nginx',
            ],
        );

        $this->mock(CertificateImportService::class, function ($mock): void {
            $mock->shouldReceive('importManual')
                ->once()
                ->andThrow(new \InvalidArgumentException('The certificate does not cover the configured hostname.'));
        });

        $this->actingAs($user)
            ->post(route('admin.certificates.import'), $this->validPayload())
            ->assertSessionHasErrorsIn('form_error', ['certificate']);
    }

    private function validPayload(): array
    {
        return [
            'source' => 'internal_ca',
            'certificate' => 'certificate-pem',
            'private_key' => 'private-key-pem',
            'intermediate_chain' => 'intermediate-pem',
            'trusted_ca_bundle' => 'trusted-root-pem',
        ];
    }
}
