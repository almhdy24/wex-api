<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ProductModel;
use Config\Database;

/**
 * Keeps products.final_price_sdg (the stored final price) in step with PriceService::finalSdg.
 * markStale() is one cheap UPDATE (all rows -> NULL) run when the rate or the rounding step changes;
 * recompute() fills NULL rows in id order, chunked and time-boxed, so it fits a cron tick
 * (docs/HOSTING-LIMITS.md rule 2) and can be re-run any number of times (idempotent).
 * Reads never use the stored value, so a stale row is never shown to a customer.
 */
final class PriceRecomputeService
{
    public function __construct(private ?PriceService $price = null, private ?ProductModel $products = null)
    {
        $this->price    ??= new PriceService();
        $this->products ??= new ProductModel();
    }

    /** Marks every stored final price stale. Returns affected rows. */
    public function markStale(): int
    {
        $db = Database::connect();
        $db->table('products')->where('final_price_sdg IS NOT NULL', null, false)->set('final_price_sdg', null)->update();

        return $db->affectedRows();
    }

    /** Stores the final price of one product (create/update path). */
    public function store(int $productId, int $priceAed): int
    {
        $final = $this->price->finalSdg($priceAed);
        Database::connect()->table('products')->where('id', $productId)->update(['final_price_sdg' => $final]);

        return $final;
    }

    /**
     * Recomputes stale rows (including soft-deleted ones, so a restore is never stale).
     *
     * @param float|null $deadline microtime(true) after which no new chunk starts
     * @return array{updated:int,more:bool}
     */
    public function recompute(int $chunk = 200, ?float $deadline = null): array
    {
        $db      = Database::connect();
        $updated = 0;
        $after   = 0;
        $chunk   = max(1, min(1000, $chunk));
        while (true) {
            if ($deadline !== null && microtime(true) >= $deadline) {
                return ['updated' => $updated, 'more' => true];
            }
            $rows = $db->table('products')->select('id, price_aed')->where('final_price_sdg IS NULL', null, false)
                ->where('id >', $after)->orderBy('id', 'ASC')->limit($chunk)->get()->getResultArray();
            if ($rows === []) {
                return ['updated' => $updated, 'more' => false];
            }
            foreach ($rows as $r) {
                $db->table('products')->where('id', (int) $r['id'])
                    ->update(['final_price_sdg' => $this->price->finalSdg((int) $r['price_aed'])]);
                $updated++;
                $after = (int) $r['id'];
            }
            SnapshotService::markDirty(); // prices changed: public snapshots rebuild within a cron tick
        }
    }
}
