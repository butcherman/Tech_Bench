<?php

namespace Tests\Feature\Admin;

use App\Enums\CertificateRequestStatus;
use App\Models\CertificateProfile;
use App\Models\CertificateRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CertificateRequestControllerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('security');
        config(['app.url' => 'https://portal.example.test']);
        CertificateProfile::firstOrCreate(
            ['identifier' => 'tech-bench-web'],
            ['name' => 'Tech Bench Web', 'consumer' => 'nginx'],
        );
    }

    public function test_guest_cannot_create_a_certificate_request(): void
    {
        $this->post(route('admin.certificates.requests.store'))
            ->assertRedirect(route('login'));
    }

    public function test_user_without_app_settings_permission_cannot_create_a_certificate_request(): void
    {
        /** @var User $user */
        $user = User::factory()->createQuietly(['role_id' => 4]);

        $this->actingAs($user)
            ->post(route('admin.certificates.requests.store'), $this->validPayload())
            ->assertForbidden();
    }

    public function test_authorized_user_can_create_and_download_a_csr_without_exposing_the_private_key(): void
    {
        /** @var User $user */
        $user = User::factory()->createQuietly(['role_id' => 1]);

        $this->actingAs($user)
            ->post(route('admin.certificates.requests.store'), $this->validPayload())
            ->assertRedirect(route('admin.certificates.index'))
            ->assertSessionHas('success');

        $request = CertificateRequest::query()->firstOrFail();

        $this->assertSame(CertificateRequestStatus::Pending, $request->status);
        $this->assertSame('portal.example.test', $request->common_name);
        Storage::disk('security')->assertExists($request->csr_path);
        Storage::disk('security')->assertExists($request->private_key_path);

        $response = $this->get(route('admin.certificates.requests.download', $request));

        $response->assertOk();
        $response->assertHeader('content-type', 'application/pkcs10');
        $download = $response->streamedContent();
        $this->assertStringContainsString('BEGIN CERTIFICATE REQUEST', $download);
        $this->assertStringNotContainsString('PRIVATE KEY', $download);
    }

    private function validPayload(): array
    {
        return [
            'common_name' => 'portal.example.test',
            'sans' => 'portal.example.test, www.example.test',
            'organization' => 'Example Company',
            'key_algorithm' => 'rsa',
            'key_size' => 2048,
        ];
    }
}
