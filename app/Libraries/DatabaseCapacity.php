<?php

declare(strict_types=1);

namespace App\Libraries;

use CodeIgniter\Database\Exceptions\DatabaseException;
use Throwable;

/** A short interruption of service. Never retry a mutation from the exception handler. */
final class DatabaseCapacity extends \RuntimeException
{
    public const RETRY_SECONDS = 2;

    public static function exhausted(Throwable $error): bool
    {
        for ($e = $error; $e !== null; $e = $e->getPrevious()) {
            if ($e instanceof self) {
                return true;
            }
            if (!$e instanceof DatabaseException && !$e instanceof \mysqli_sql_exception && !$e instanceof \PDOException) {
                continue;
            }
            // CI's connection wrapper can discard the driver code and previous exception.
            if (in_array((int) $e->getCode(), [1040, 1203], true)
                || preg_match('/too many connections|already has more than [\x27"]?max_user_connections|exceeded the [\x27"]?max_user_connections/i', $e->getMessage())) {
                return true;
            }
        }
        return false;
    }
}
