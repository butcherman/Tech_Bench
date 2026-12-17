<?php

namespace Tests\Unit\Services\Certificates;

use App\Services\Certificates\CertificateDeploymentLock;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class CertificateDeploymentLockUnitTest extends TestCase
{
    public function test_it_runs_the_operation_while_holding_the_shared_lock(): void
    {
        $executed = false;

        $result = app(CertificateDeploymentLock::class)->run(function () use (&$executed): string {
            $executed = true;

            return 'completed';
        });

        $this->assertTrue($executed);
        $this->assertSame('completed', $result);

        $lock = Cache::lock(CertificateDeploymentLock::KEY, 10);
        $this->assertTrue($lock->get());
        $lock->release();
    }

    public function test_it_rejects_an_operation_when_another_deployment_holds_the_lock(): void
    {
        $heldLock = Cache::lock(CertificateDeploymentLock::KEY, 10);
        $this->assertTrue($heldLock->get());

        try {
            app(CertificateDeploymentLock::class)->run(
                fn () => $this->fail('The operation must not run while another deployment holds the lock.')
            );

            $this->fail('A concurrent certificate operation should be rejected.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('already in progress', $exception->getMessage());
        } finally {
            $heldLock->release();
        }
    }
}
