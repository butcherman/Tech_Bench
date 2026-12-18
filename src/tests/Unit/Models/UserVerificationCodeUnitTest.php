<?php

namespace Tests\Unit\Models;

use App\Models\User;
use App\Models\UserVerificationCode;
use Carbon\Carbon;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class UserVerificationCodeUnitTest extends TestCase
{
    /** @var UserVerificationCode */
    protected $model;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake();

        $this->model = UserVerificationCode::create([
            'user_id' => User::factory()->create()->user_id,
            'code' => '1234',
            'expires_at' => Carbon::now()->addMinutes(10),
        ]);
    }

    /*
    |---------------------------------------------------------------------------
    | Additional Methods
    |---------------------------------------------------------------------------
    */
    public function test_is_expired_valid(): void
    {
        $this->assertFalse($this->model->isExpired());
    }

    public function test_is_expired_true(): void
    {
        $this->travel(10)->minutes();

        $this->assertTrue($this->model->isExpired());
    }
}
