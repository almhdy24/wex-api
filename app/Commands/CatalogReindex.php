<?php

declare(strict_types=1);

namespace App\Commands;

use App\Services\CatalogIndexService;
use App\Services\SpecSchemaService;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/** php spark catalog:reindex — rebuilds search_text and spec_index for all products (idempotent, chunked). */
class CatalogReindex extends BaseCommand
{
    protected $group       = 'Wex';
    protected $name        = 'catalog:reindex';
    protected $description = 'Rebuild the catalog search text and the spec filter index.';

    public function run(array $params)
    {
        SpecSchemaService::flush();
        $n = (new CatalogIndexService())->rebuildAll(200);
        CLI::write("products reindexed: {$n}");
    }
}
