<?php

declare(strict_types=1);

namespace App\Services;

use App\Libraries\AuditRedactor;

/**
 * Scrubs secrets and raw bank numbers out of audit_logs rows written before write-time redaction existed.
 * Walks ids ascending in small chunks and stops at the wall-time budget (docs/HOSTING-LIMITS.md rule 2);
 * the returned last_id lets the next run resume. Idempotent: clean rows are never rewritten.
 */
final class AuditRedactService
{
    public const CHUNK = 200;

    /** @return array{scanned:int,scrubbed:int,last_id:int,done:bool} */
    public function run(int $fromId = 0, float $budgetSeconds = 15.0, int $chunk = self::CHUNK): array
    {
        $db       = \Config\Database::connect();
        $deadline = microtime(true) + max(0.5, $budgetSeconds);
        $scanned  = $scrubbed = 0;
        $last     = $fromId;
        $done     = false;

        while (true) {
            $rows = $db->table('audit_logs')->select('id, details')->where('id >', $last)
                ->orderBy('id', 'ASC')->limit($chunk)->get()->getResultArray();
            if ($rows === []) {
                $done = true;
                break;
            }
            foreach ($rows as $r) {
                $last = (int) $r['id'];
                $scanned++;
                $d = json_decode((string) $r['details'], true);
                if (!is_array($d) || $d === []) {
                    continue;
                }
                $clean = AuditRedactor::redact($d);
                if ($clean !== $d) {
                    $db->table('audit_logs')->where('id', $last)->update(['details' => json_encode($clean, JSON_UNESCAPED_UNICODE)]);
                    $scrubbed++;
                }
            }
            if (microtime(true) >= $deadline) {
                break;
            }
        }

        return ['scanned' => $scanned, 'scrubbed' => $scrubbed, 'last_id' => $last, 'done' => $done];
    }
}
