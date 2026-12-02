<?php

declare(strict_types=1);

namespace App\Database\Seeds;

use CodeIgniter\Database\Seeder;

/** Seeds the 8 store pages (idempotent, never overwrites an edited page). `php spark pages:seed-policies` runs the same service. */
class PolicyPagesSeeder extends Seeder
{
    public function run()
    {
        (new \App\Services\PolicyPagesSeeder())->seed();
    }
}
