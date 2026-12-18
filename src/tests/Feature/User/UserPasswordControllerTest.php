<?php

namespace Tests\Feature\User;

use App\Models\User;
use Tests\TestCase;

class UserPasswordControllerTest extends TestCase
{
    /*
    |---------------------------------------------------------------------------
    | Invoke Method
    |---------------------------------------------------------------------------
    */
    public function test_invoke_guest(): void
    {
        $response = $this->get(route('user.change-password.show'));

        $response->assertStatus(302)
            ->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_invoke(): void
    {
        /** @var User $user */
        $user = User::factory()->createQuietly();

        $response = $this->actingAs($user)
            ->get(route('user.change-password.show'));

        $response->assertSuccessful();
    }

    /**
     * Test Submitting the Change Password form (processed by Fortify)
     */
    public function test_submit_password_change_guest(): void
    {
        $data = [
            'current_password' => 'password',
            'password' => $pass = 'newS3cureP@ss',
            'password_confirmation' => $pass,
        ];

        $response = $this->put(route('user-password.update', $data));

        $response->assertStatus(302)
            ->assertRedirect(route('login'));
        $this->assertGuest();
    }

    /**
     * Test Submitting the Change Password form (processed by Fortify)
     */
    public function test_submit_password_change(): void
    {
        /** @var User $user */
        $user = User::factory()->createQuietly();
        $data = [
            'current_password' => 'password',
            'password' => $pass = 'newS3cureP@ss',
            'password_confirmation' => $pass,
        ];

        $response = $this->actingAs($user)
            ->put(route('user-password.update', $data));

        $response->assertStatus(302);
    }

    /**
     * Test Password Complexity rules
     */
    public function test_change_password_no_lowercase_enabled(): void
    {
        /** @var User $user */
        $user = User::factory()->createQuietly();
        $data = [
            'current_password' => 'password',
            'password' => $pass = 'N3WSECUREPA33!',
            'password_confirmation' => $pass,
        ];

        $response = $this->actingAs($user)
            ->put(route('user-password.update'), $data);

        $response->assertStatus(302)
            ->assertInvalid();
    }

    public function test_change_password_no_lowercase_disabled(): void
    {
        config(['auth.passwords.settings.contains_lowercase' => false]);

        /** @var User $user */
        $user = User::factory()->createQuietly();
        $data = [
            'current_password' => 'password',
            'password' => $pass = 'N3WSECUREPA33!',
            'password_confirmation' => $pass,
        ];

        $response = $this->actingAs($user)
            ->put(route('user-password.update'), $data);

        $response->assertStatus(302)
            ->assertValid();
    }

    public function test_change_password_no_uppercase_enabled(): void
    {
        /** @var User $user */
        $user = User::factory()->createQuietly();
        $data = [
            'current_password' => 'password',
            'password' => $pass = 'n3wsecurepa33!',
            'password_confirmation' => $pass,
        ];

        $response = $this->actingAs($user)
            ->put(route('user-password.update'), $data);

        $response->assertStatus(302)
            ->assertInvalid();
    }

    public function test_change_password_no_uppercase_disabled(): void
    {
        config(['auth.passwords.settings.contains_uppercase' => false]);

        /** @var User $user */
        $user = User::factory()->createQuietly();
        $data = [
            'current_password' => 'password',
            'password' => $pass = 'n3wsecurepa33!',
            'password_confirmation' => $pass,
        ];

        $response = $this->actingAs($user)
            ->put(route('user-password.update'), $data);

        $response->assertStatus(302)
            ->assertValid();
    }

    public function test_change_password_no_number_enabled(): void
    {
        /** @var User $user */
        $user = User::factory()->createQuietly();
        $data = [
            'current_password' => 'password',
            'password' => $pass = 'NewSecurePass!',
            'password_confirmation' => $pass,
        ];

        $response = $this->actingAs($user)
            ->put(route('user-password.update'), $data);

        $response->assertStatus(302)
            ->assertInvalid();
    }

    public function test_change_password_no_number_disabled(): void
    {
        config(['auth.passwords.settings.contains_number' => false]);

        /** @var User $user */
        $user = User::factory()->createQuietly();
        $data = [
            'current_password' => 'password',
            'password' => $pass = 'NewSecurePass!',
            'password_confirmation' => $pass,
        ];

        $response = $this->actingAs($user)
            ->put(route('user-password.update'), $data);

        $response->assertStatus(302)
            ->assertValid();
    }

    public function test_change_password_no_special_enabled(): void
    {
        /** @var User $user */
        $user = User::factory()->createQuietly();
        $data = [
            'current_password' => 'password',
            'password' => $pass = 'N3wSecurePa33',
            'password_confirmation' => $pass,
        ];

        $response = $this->actingAs($user)
            ->put(route('user-password.update'), $data);

        $response->assertStatus(302)
            ->assertInvalid();
    }

    public function test_change_password_no_special_disabled(): void
    {
        config(['auth.passwords.settings.contains_special' => false]);

        /** @var User $user */
        $user = User::factory()->createQuietly();
        $data = [
            'current_password' => 'password',
            'password' => $pass = 'N3wSecurePa33',
            'password_confirmation' => $pass,
        ];

        $response = $this->actingAs($user)
            ->put(route('user-password.update'), $data);

        $response->assertStatus(302)
            ->assertValid();
    }

    public function test_change_password_no_compromised_enabled(): void
    {
        config(['auth.password.settings.disable_compromised' => true]);

        /** @var User $user */
        $user = User::factory()->createQuietly();
        $data = [
            'current_password' => 'password',
            'password' => $pass = 'password123',
            'password_confirmation' => $pass,
        ];

        $response = $this->actingAs($user)
            ->put(route('user-password.update'), $data);

        $response->assertStatus(302)
            ->assertInvalid();
    }
}
