<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Model;

/** Previous versions of a page (last KEEP per page). Plain arrays: rows are copied back, never edited. */
class PageRevisionModel extends Model
{
    public const KEEP = 10;

    protected $table            = 'page_revisions';
    protected $primaryKey       = 'id';
    protected $useAutoIncrement = true;
    protected $returnType       = 'array';
    protected $protectFields    = true;
    protected $allowedFields    = ['page_id', 'title', 'body', 'title_en', 'body_en', 'effective_date', 'user_id', 'created_at'];
    protected $useTimestamps    = false;

    /** @return list<array<string,mixed>> newest first */
    public function forPage(int $pageId): array
    {
        return $this->where('page_id', $pageId)->orderBy('id', 'DESC')->findAll(self::KEEP);
    }

    /** Deletes every revision of the page beyond the newest KEEP. */
    public function prune(int $pageId): void
    {
        $keep = array_column($this->select('id')->where('page_id', $pageId)->orderBy('id', 'DESC')->findAll(self::KEEP), 'id');
        if (count($keep) >= self::KEEP) {
            $this->where('page_id', $pageId)->where('id <', (int) min($keep))->delete();
        }
    }
}
