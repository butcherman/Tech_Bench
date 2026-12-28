<?php

namespace Database\Seeders;

use App\Models\CertificateProfile;
use Illuminate\Database\Seeder;

class CertificateProfileSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        CertificateProfile::updateOrCreate(
            ['identifier' => 'tech-bench-web'],
            [
                'name' => 'Tech Bench Web',
                'consumer' => 'nginx',
                'description' => 'TLS certificate used by the Tech Bench web interface.',
                'renewal_enabled' => false,
            ],
        );
    }
}
