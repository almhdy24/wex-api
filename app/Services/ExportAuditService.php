<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\ExportEntity;

/** Records that a CSV export happened (who, what, how many rows, which filters). Never stores exported data or PII. */
final class ExportAuditService
{
    public function __construct(private ?AuditLogService $audit = null)
    {
        $this->audit ??= new AuditLogService();
    }

    /** @param array<string,scalar> $filters already reduced to the allowlist by ExportLogRequest */
    public function record(?int $actorId, ExportEntity $entity, int $rowCount, array $filters, ?string $ip): array
    {
        $this->audit->log($actorId, $entity->action(), $entity->auditEntity(), null, [
            'entity'    => $entity->value,
            'row_count' => $rowCount,
            'filters'   => $filters,
        ], $ip);

        return ['action' => $entity->action(), 'entity' => $entity->value, 'row_count' => $rowCount, 'filters' => $filters];
    }
}
