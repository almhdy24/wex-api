<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\ConflictException;
use App\Exceptions\NotFoundException;
use App\Models\ProductModel;
use App\Models\WishlistItemModel;

/**
 * Server-side favorites. Every query is scoped by the authenticated user id; rows are addressed by
 * product id, never by a wishlist row id, so there is no foreign identifier to tamper with (IDOR-safe).
 */
class WishlistService
{
    public const MAX_ITEMS = 200;

    public function __construct(
        protected ?WishlistItemModel $items = null,
        protected ?ProductModel $products = null,
        protected ?ProductService $productService = null
    ) {
        $this->items          ??= new WishlistItemModel();
        $this->products       ??= new ProductModel();
        $this->productService ??= new ProductService();
    }

    /** @return array{ids:list<int>,products:list<array<string,mixed>>} only still-active products, newest first */
    public function list(int $userId): array
    {
        $ids = $this->items->productIdsFor($userId, self::MAX_ITEMS);
        if ($ids === []) {
            return ['ids' => [], 'products' => []];
        }
        $rows = $this->products->where('is_active', 1)->whereIn('id', $ids)->findAll();
        $byId = [];
        foreach ($rows as $p) {
            $byId[(int) $p->id] = $p;
        }
        $ordered = [];
        foreach ($ids as $id) {
            if (isset($byId[$id])) {
                $ordered[] = $byId[$id];
            }
        }

        return [
            'ids'      => array_map(static fn ($p) => (int) $p->id, $ordered),
            'products' => $this->productService->formatList($ordered),
        ];
    }

    /** Idempotent: adding twice is a success and keeps one row. */
    public function add(int $userId, int $productId): void
    {
        $p = $this->products->find($productId);
        if (!$p || !$p->is_active) {
            throw new NotFoundException(lang('Store.product_unavailable'));
        }
        $db = \Config\Database::connect();
        $exists = $db->table('wishlist_items')->where('user_id', $userId)->where('product_id', $productId)->countAllResults() > 0;
        if ($exists) {
            return;
        }
        if ($this->items->countFor($userId) >= self::MAX_ITEMS) {
            throw new ConflictException(lang('Store.wishlist_full', [self::MAX_ITEMS]));
        }
        try {
            $this->items->insert(['user_id' => $userId, 'product_id' => $productId, 'created_at' => gmdate('Y-m-d H:i:s')]);
        } catch (\Throwable $e) {
            // Lost a race against the unique index: the row exists, which is the desired state.
            if (!$db->table('wishlist_items')->where('user_id', $userId)->where('product_id', $productId)->countAllResults()) {
                throw $e;
            }
        }
    }

    /** Idempotent: removing something absent is a success. */
    public function remove(int $userId, int $productId): void
    {
        $this->items->where('user_id', $userId)->where('product_id', $productId)->delete();
    }
}
