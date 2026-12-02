<?php

declare(strict_types=1);

namespace App\Commands;

use App\Services\PolicyPagesSeeder;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

class PagesSeedPolicies extends BaseCommand
{
    protected $group       = 'WEX';
    protected $name        = 'pages:seed-policies';
    protected $description = 'Creates the 8 store pages (privacy, terms, returns, delivery, contact, faq, delete-account, about) when missing. Never overwrites an edited page.';

    public function run(array $params)
    {
        foreach ((new PolicyPagesSeeder())->seed() as $k => $slugs) {
            CLI::write(str_pad($k, 10) . ($slugs === [] ? '-' : implode(', ', $slugs)));
        }
    }
}
