<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\ValidationFailedException;
use App\Libraries\ArabicSearch;
use App\Libraries\CatalogCursor;
use App\Models\UserModel;
use Config\Database;
use Config\Wex;

/**
 * Read-only customer list for admin and staff: role customer, not soft-deleted, not a purged tombstone.
 * Cursor on id DESC. orders_count and last_order_at come from ONE grouped query over the page's ids
 * (orders.user_id index), so the query count does not grow with the page.
 */
final class AdminCustomerService
{
    private const SCOPE = 'admin_customers';

    /** @param array{limit:int,cursor:?string,q?:string,is_active?:int} $f */
    public function list(array $f): array
    {
        $limit   = $f['limit'];
        $filters = array_diff_key($f, ['limit' => 1, 'cursor' => 1]);
        $users   = new UserModel();
        $users->where('role', Wex::ROLE_CUSTOMER)->where('purged_at IS NULL');
        if (isset($f['is_active'])) {
            $users->where('is_active', $f['is_active']);
        }
        if (isset($f['q'])) {
            $norm = ArabicSearch::normalize($f['q']);
            $users->groupStart()->like('email', $f['q'])->orLike('phone', $f['q']);
            if ($norm !== '') {
                $users->orLike('name_search', $norm);
            }
            $users->groupEnd();
        }
        $total = $users->countAllResults(false);

        if ($f['cursor'] !== null) {
            $dec = CatalogCursor::decode($f['cursor'], self::SCOPE, $filters);
            if ($dec === null) {
                throw new ValidationFailedException(['cursor' => lang('AdminList.cursor_invalid')]);
            }
            $users->where('id <', $dec['id']);
        }
        $rows    = $users->select('id, name, email, phone, is_active, created_at')->orderBy('id', 'DESC')->findAll($limit + 1);
        $hasMore = count($rows) > $limit;
        $rows    = array_slice($rows, 0, $limit);

        $stats = [];
        if ($rows !== []) {
            $agg = Database::connect()->table('orders')
                ->select('user_id, COUNT(*) AS n, MAX(created_at) AS last_at')
                ->whereIn('user_id', array_map(static fn ($u) => (int) $u->id, $rows))
                ->groupBy('user_id')->get()->getResultArray();
            foreach ($agg as $a) {
                $stats[(int) $a['user_id']] = $a;
            }
        }
        $iso   = static fn (?string $t): ?string => $t ? gmdate('Y-m-d\TH:i:s\Z', strtotime($t)) : null;
        $items = array_map(static fn ($u) => [
            'id'            => (int) $u->id,
            'name'          => $u->name,
            'email'         => $u->email,
            'phone'         => $u->phone,
            'orders_count'  => (int) ($stats[(int) $u->id]['n'] ?? 0),
            'last_order_at' => $iso($stats[(int) $u->id]['last_at'] ?? null),
            'is_active'     => (bool) $u->is_active,
            'created_at'    => $iso($u->created_at ? (string) $u->created_at : null),
        ], $rows);
        $next = $hasMore && $rows !== [] ? CatalogCursor::encode((int) end($rows)->id, self::SCOPE, $filters) : null;

        return ['items' => $items, 'meta' => ['limit' => $limit, 'next_cursor' => $next, 'has_more' => $hasMore, 'total' => $total]];
    }
}
