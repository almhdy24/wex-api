<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use App\Services\SnapshotService;

/**
 * Any save/delete through the model marks the public JSON snapshots dirty (one touch of a tiny marker file,
 * no query). The cron task rebuilds them within one tick. Models that already declare callbacks merge
 * 'markSnapshotsDirty' into their own arrays.
 */
trait MarksSnapshotsDirty
{
    protected function markSnapshotsDirty(array $data): array
    {
        SnapshotService::markDirty();

        return $data;
    }
}
