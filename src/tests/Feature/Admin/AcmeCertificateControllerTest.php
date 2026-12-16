<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use Tests\TestCase;

class AcmeCertificateControllerTest extends TestCase
{
    public function test_guest_cannot_access_acme_certificate_actions(): void
    {
        $this->post(route('admin.certificates.acme.account'), [
            'contact_email' => 'admin@example.test',
        ])->assertRedirect(route('login'));

        $this->assertGuest();
    }

    public function test_users_without_app_settings_permission_cannot_access_acme_certificate_actions(): void
    {
        $user = User::factory()->createQuietly(['role_id' => 4]);

        $this->actingAs($user)
            ->post(route('admin.certificates.acme.account'), [
                'contact_email' => 'admin@example.test',
            ])
            ->assertForbidden();

        $this->actingAs($user)
            ->post(route('admin.certificates.requests.acme', 1), [
                'challenge_type' => 'dns-01',
            ])
            ->assertForbidden();

        $this->actingAs($user)
            ->post(route('admin.certificates.acme.process-and-issue', 1))
            ->assertForbidden();

        $this->actingAs($user)
            ->post(route('admin.certificates.acme.verify-dns', 1))
            ->assertForbidden();

        $this->actingAs($user)
            ->post(route('admin.certificates.acme.acknowledge', 1))
            ->assertForbidden();

        $this->actingAs($user)
            ->post(route('admin.certificates.acme.finalize', 1))
            ->assertForbidden();
    }

    public function test_acme_account_registration_requires_a_valid_contact_email(): void
    {
        $user = User::factory()->createQuietly(['role_id' => 1]);

        $this->actingAs($user)
            ->from(route('admin.certificates.index'))
            ->post(route('admin.certificates.acme.account'), [
                'contact_email' => 'not-an-email',
            ])
            ->assertSessionHasErrors(['contact_email'], 'default');
    }
}
