<?php

declare(strict_types=1);

namespace App\Exceptions;

/** Upload refused: managed disk usage reached 90% of disk_budget_mb. A 422 on the standard error contract. */
class DiskBudgetExceededException extends ValidationFailedException
{
    public function __construct()
    {
        $m = lang('Hosting.disk_full');
        parent::__construct($m, ['storage' => $m]);
    }
}
