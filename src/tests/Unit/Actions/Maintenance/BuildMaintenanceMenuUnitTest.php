<?php

namespace Tests\Unit\Actions\Maintenance;

use App\Actions\Maintenance\BuildMaintenanceMenu;
use App\Models\User;
use Tests\TestCase;

class BuildMaintenanceMenuUnitTest extends TestCase
{
    /*
    |---------------------------------------------------------------------------
    | __invoke()
    |---------------------------------------------------------------------------
    */
    public function test_invoke_as_installer(): void
    {
        /** @var User $user */
        $user = User::factory()->create(['role_id' => 1]);
        $shouldBe = $this->getBaseMenu();

        $testObj = new BuildMaintenanceMenu;
        $menu = $testObj($user);

        $this->assertEquals($shouldBe, $menu);
    }

    /*
    |---------------------------------------------------------------------------
    | Testing Methods
    |---------------------------------------------------------------------------
    */
    private function getBaseMenu(): array
    {
        return [
            'Logging' => [
                [
                    'label' => 'View Logs',
                    'icon' => 'bug',
                    'route' => route('maint.logs.index'),
                ],
                [
                    'label' => 'Log Settings',
                    'icon' => 'wrench',
                    'route' => route('maint.logs.settings.show'),
                ],
            ],
            'System' => [
                [
                    'label' => 'System Status',
                    'icon' => 'temperature-three-quarters',
                    'route' => route('maint.status.index'),
                ],
                [

                    'label' => 'Backups',
                    'icon' => 'fa-hdd',
                    'route' => route('maint.backups.index'),
                ],
            ],
            'Security' => [
                [
                    'label' => 'SSL Certificates',
                    'icon' => 'fa-lock',
                    'route' => route('admin.certificates.index'),
                ],
            ],
        ];
    }
}
