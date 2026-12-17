<?php

namespace App\Services\Certificates;

use Illuminate\Support\Facades\Cache;
use RuntimeException;

class CertificateDeploymentLock
{
    public const KEY = 'certificate-deployment:tech-bench-web';

    private const TTL_SECONDS = 180;

    /**
     * Serialize every operation that can change or reconcile the live
     * Tech Bench web certificate.
     */
    public function run(callable $callback): mixed
    {
        $lock = Cache::lock(self::KEY, self::TTL_SECONDS);

        if (! $lock->get()) {
            throw new RuntimeException(
                'A certificate deployment or reconciliation is already in progress. Please try again shortly.'
            );
        }

        try {
            return $callback();
        } finally {
            $lock->release();
        }
    }
}
