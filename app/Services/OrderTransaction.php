<?php

declare(strict_types=1);

namespace App\Services;

use CodeIgniter\Database\BaseConnection;
use Config\Database;
use RuntimeException;

/** Manual order transactions keep rollback and replay handling in the caller. */
final class OrderTransaction
{
    public static function begin(): BaseConnection
    {
        $db = Database::connect();
        // Never clear a failure from an enclosing transaction.
        if ($db->transDepth === 0) {
            $db->resetTransStatus();
        }
        if (!$db->transBegin()) {
            throw new RuntimeException('Could not start order transaction');
        }

        return $db;
    }

    public static function commit(BaseConnection $db): void
    {
        // CI can return false on a query error without throwing. A manual
        // transCommit alone would still commit the preceding writes.
        if (!$db->transStatus() || !$db->transCommit()) {
            throw new RuntimeException('Could not complete order transaction');
        }
    }
}
