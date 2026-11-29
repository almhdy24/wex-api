<?php

declare(strict_types=1);

namespace App\Libraries;

use Throwable;

final class SchemaDrift
{
    /**
     * Returns the missing column name when the exception (or a previous one) is a
     * "no such column / Unknown column" database error, else null.
     */
    public static function missingColumn(Throwable $e): ?string
    {
        for ($i = 0; $e !== null && $i < 5; $i++, $e = $e->getPrevious()) {
            if (!self::isDbException($e)) {
                continue;
            }
            $m = $e->getMessage();
            if (preg_match('/no such column:\s*([\w.`"]+)/i', $m, $r) === 1
                || preg_match("/Unknown column '([^']+)'/i", $m, $r) === 1
                || preg_match('/column "?([\w.]+)"? (?:of relation "?\w+"? )?does not exist/i', $m, $r) === 1) {
                return trim($r[1], '`"');
            }
            if (preg_match('/has no column named\s+([\w`"]+)/i', $m, $r) === 1) {
                return trim($r[1], '`"');
            }
        }

        return null;
    }

    private static function isDbException(Throwable $e): bool
    {
        return $e instanceof \PDOException
            || $e instanceof \mysqli_sql_exception
            || $e instanceof \CodeIgniter\Database\Exceptions\DatabaseException;
    }
}
