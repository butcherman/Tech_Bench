<?php

namespace Tests\Feature\_Console\Auth;

use App\Models\User;
use App\Models\UserVerificationCode;
use Tests\TestCase;

class ClearValidationCodesCommandTest extends TestCase
{
    /*
    |---------------------------------------------------------------------------
    | Handle Method
    |---------------------------------------------------------------------------
    */
    public function test_handle_no_codes_in_db(): void
    {
        $this->artisan('auth:clear-validation-codes')
            ->assertExitCode(0);
    }

    public function test_handle_expired_codes(): void
    {
        $userList = User::factory()->count(10)->create();

        foreach ($userList as $key => $user) {
            UserVerificationCode::create([
                'user_id' => $user->user_id,
                'code' => rand(1000, 9999),
                'expires_at' => $key % 2 === 0 ? now()->subMinutes(1) : now()->addMinutes(10),
                'attempts' => 0,
            ]);
        }

        $this->artisan('auth:clear-validation-codes')
            ->assertExitCode(0);

        $remaining = UserVerificationCode::all();

        $this->assertCount(5, $remaining);
    }
}
