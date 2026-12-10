<?php

namespace Tests\Feature\Init;

use App\Actions\Maintenance\ProcessUploadedBackup;
use App\Exceptions\Maintenance\BackupFileInvalidException;
use App\Models\BackupRun;
use App\Models\User;
use ArthurPatriot\Tus\Helpers\TusFile;
use Illuminate\Support\Facades\Exceptions;
use Inertia\Testing\AssertableInertia as Assert;
use Mockery\MockInterface;
use Tests\TestCase;

class RestoreBackupControllerTest extends TestCase
{
    /*
    |---------------------------------------------------------------------------
    | Create Method
    |---------------------------------------------------------------------------
    */
    public function test_create_guest(): void
    {
        config(['app.first_time_setup' => true]);

        $response = $this->get(route('init.restore.create'));

        $response->assertStatus(302)
            ->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_create(): void
    {
        config(['app.first_time_setup' => true]);

        /** @var User $user */
        $user = User::find(1);

        $response = $this->actingAs($user)->get(route('init.restore.create'));

        $response->assertSuccessful()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Init/Restore')
            );
    }

    /*
    |---------------------------------------------------------------------------
    | Store Method
    |---------------------------------------------------------------------------
    */
    public function test_store_guest(): void
    {
        config(['app.first_time_setup' => true]);

        $tusFile = new TusFile(
            id: 'test-backup',
            path: 'backup.zip',
            metadata: [
                'name' => 'backup.zip',
                'purpose' => 'backup',
                'extension' => 'zip',
                'size' => 6,
            ],
        );

        $data = [
            'upload_id' => $tusFile->id,
        ];

        $response = $this->post(route('init.restore.store'), $data);

        $response->assertStatus(302)
            ->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_store(): void
    {
        config(['app.first_time_setup' => true]);

        /** @var User $user */
        $user = User::find(1);
        $tusFile = new TusFile(
            id: 'test-backup',
            path: 'backup.zip',
            metadata: [
                'name' => 'backup.zip',
                'purpose' => 'backup',
                'extension' => 'zip',
                'size' => 6,
            ],
        );

        $data = [
            'upload_id' => $tusFile->id,
        ];

        $this->mock(ProcessUploadedBackup::class, function (MockInterface $mock) use ($tusFile) {
            $mock->shouldReceive('__invoke')->once()->with($tusFile->id);
        });

        $response = $this->actingAs($user)
            ->post(route('init.restore.store'), $data);

        $response->assertStatus(302)
            ->assertSessionHas('success', 'File Uploaded');
    }

    public function test_store_invalid_backup(): void
    {
        config(['app.first_time_setup' => true]);

        Exceptions::fake();

        /** @var User $user */
        $user = User::find(1);
        $tusFile = new TusFile(
            id: 'test-backup',
            path: 'backup.zip',
            metadata: [
                'name' => 'backup.zip',
                'purpose' => 'backup',
                'extension' => 'zip',
                'size' => 6,
            ],
        );

        $data = [
            'upload_id' => $tusFile->id,
        ];

        $this->mock(ProcessUploadedBackup::class, function (MockInterface $mock) use ($tusFile) {
            $mock->shouldReceive('__invoke')
                ->once()
                ->with($tusFile->id)
                ->andThrow(BackupFileInvalidException::class);
        });

        $response = $this->actingAs($user)
            ->post(route('init.restore.store'), $data);

        $response->assertStatus(302)
            ->assertSessionHas('error');
    }

    /*
    |---------------------------------------------------------------------------
    | Show Method
    |---------------------------------------------------------------------------
    */
    public function test_show_guest(): void
    {
        config(['app.first_time_setup' => true]);

        $response = $this->get(route('init.restore.show'));

        $response->assertStatus(302)
            ->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_show(): void
    {
        config(['app.first_time_setup' => true]);

        /** @var User $user */
        $user = User::find(1);
        $run = BackupRun::factory()->create();

        $response = $this->actingAs($user)->get(route('init.restore.show'));

        $response->assertSuccessful()
            ->assertJson($run->toArray());
    }
}
