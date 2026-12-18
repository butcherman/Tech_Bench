<?php

namespace Tests\Feature\Init;

use App\Jobs\User\UpdatePasswordExpireJob;
use App\Models\User;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SaveSetupControllerTest extends TestCase
{
    /*
    |---------------------------------------------------------------------------
    | Invoke Method
    |---------------------------------------------------------------------------
    */
    public function test_invoke_guest(): void
    {
        config(['app.first_time_setup' => true]);
        config(['app.env' => 'local']);

        $response = $this->get(route('init.save-setup'));

        $response->assertStatus(302)
            ->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_invoke(): void
    {
        // Create Fake .env file to be overwritten during test
        Storage::fake();
        Event::fake();
        Queue::fake();

        $env = [
            'APP_KEY=test',
            'APP_URL=https://localhost',
            'BASE_URL=localhost',
        ];

        Storage::put('envTest/.env.testing', print_r(implode("\r\n", $env), true));
        $filePath = Storage::path('envTest');

        App::useEnvironmentPath($filePath);

        /** @var User $user */
        $user = User::find(1);
        $data = [
            'setup' => [

                'application-settings' => [
                    'url' => 'https://someUrl.noSite',
                    'timezone' => 'UTC',
                    'max_filesize' => 123456,
                    'company_name' => 'Bobs Fancy Cats',
                    'home_links' => [[], [], []],
                ],
                'email-settings' => [
                    'from_address' => 'new@email.org',
                    'username' => 'testName',
                    'password' => 'blahBlah',
                    'host' => 'randomHost.com',
                    'port' => 25,
                    'encryption' => 'none',
                    'require_auth' => true,
                ],
                'security' => [
                    'password' => [
                        'expire' => '60',
                        'min_length' => '12',
                        'contains_uppercase' => 'false',
                        'contains_lowercase' => 'false',
                        'contains_number' => 'false',
                        'contains_special' => 'false',
                        'disable_compromised' => 'false',
                    ],
                    'twoFa' => [
                        'enables' => true,
                        'required' => false,
                        'allow_save_device' => true,
                        'methods' => [
                            'email' => true,
                            'authenticator' => true,
                        ],
                    ],
                ],
                'admin' => [
                    'email' => 'admin@em.fake',
                    'first_name' => 'Some',
                    'last_name' => 'Dude',
                    'role_id' => 1,
                    'password' => 'MyCoolPassword!!',
                    'password_confirmation' => 'MyCoolPassword!!',
                ],
            ],
        ];

        $response = $this->actingAs($user)
            ->withSession($data)
            ->get(route('init.save-setup'));

        $response->assertSuccessful();

        Queue::assertPushed(UpdatePasswordExpireJob::class);
    }
}
