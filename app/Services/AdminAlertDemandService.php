<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\ValidationFailedException;
use App\Libraries\CatalogCursor;
use Config\Database;

/**
 * Demand behind customer alerts, for the admin: how many people wait for each product (back in stock / price drop).
 * Never exposes who (no user ids, no emails). Pages by product id (DESC) so a product's two alert types stay on one
 * page; 2 queries per page whatever its size (docs/HOSTING-LIMITS.md rule 3).
 */
final class AdminAlertDemandService
{
    private const SCOPE = 'admin_alerts';

    /** @param array{limit:int,cursor:?string,type?:string} $f */
    public function list(array $f): array
    {
        $db      = Database::connect();
        $limit   = $f['limit'];
        $filters = isset($f['type']) ? ['type' => $f['type']] : [];

        $ids = $db->table('product_alerts')->select('product_id')->where('notified_at IS NULL');
        if (isset($f['type'])) {
            $ids->where('type', $f['type']);
        }
        if ($f['cursor'] !== null) {
            $dec = CatalogCursor::decode($f['cursor'], self::SCOPE, $filters);
            if ($dec === null) {
                throw new ValidationFailedException(['cursor' => lang('AdminList.cursor_invalid')]);
            }
            $ids->where('product_id <', $dec['id']);
        }
        $pids    = array_map(static fn ($r) => (int) $r['product_id'], $ids->groupBy('product_id')->orderBy('product_id', 'DESC')->limit($limit + 1)->get()->getResultArray());
        $hasMore = count($pids) > $limit;
        $pids    = array_slice($pids, 0, $limit);

        $items = [];
        if ($pids !== []) {
            $g = $db->table('product_alerts a')
                ->select('a.product_id, a.type, COUNT(*) AS waiting_count, MIN(a.created_at) AS oldest_at, p.name, p.slug, p.stock_quantity')
                ->join('products p', 'p.id = a.product_id', 'left')
                ->where('a.notified_at IS NULL')
                ->whereIn('a.product_id', $pids)
                ->groupBy('a.product_id, a.type, p.name, p.slug, p.stock_quantity')
                ->orderBy('a.product_id', 'DESC')->orderBy('a.type', 'ASC');
            if (isset($f['type'])) {
                $g->where('a.type', $f['type']);
            }
            foreach ($g->get()->getResultArray() as $r) {
                $items[] = [
                    'product_id'     => (int) $r['product_id'],
                    'product_name'   => $r['name'],
                    'product_slug'   => $r['slug'],
                    'stock_quantity' => $r['stock_quantity'] !== null ? (int) $r['stock_quantity'] : null,
                    'type'           => (string) $r['type'],
                    'waiting_count'  => (int) $r['waiting_count'],
                    'oldest_at'      => $r['oldest_at'] ? gmdate('Y-m-d\TH:i:s\Z', strtotime((string) $r['oldest_at'])) : null,
                ];
            }
        }
        $next = $hasMore && $pids !== [] ? CatalogCursor::encode((int) end($pids), self::SCOPE, $filters) : null;

        return ['items' => $items, 'meta' => ['limit' => $limit, 'next_cursor' => $next, 'has_more' => $hasMore]];
    }
}
