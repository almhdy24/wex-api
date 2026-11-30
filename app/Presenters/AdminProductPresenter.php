<?php

namespace App\Presenters;

use App\Entities\Product;
use App\Services\PricingService;

/**
 * AdminProductPresenter
 *
 * Formats products for admin responses, including AED prices, conversion rates,
 * raw stock quantities, and active statuses.
 */
class AdminProductPresenter
{
    /**
     * Formats a single product for admin responses.
     */
    public static function present(array|Product $data, ?int $rateSdg = null, ?array $brandNames = null, ?PricingService $pricing = null): array
    {
        $arr = is_array($data) ? $data : $data->toArray();
        $brandId = isset($arr['brand_id']) ? (int) $arr['brand_id'] : null;
        if ($brandNames === null && $brandId) {
            $brandNames = self::brandNames([$brandId]);
        }
        // One shared instance per list: it caches the rounding step, a fresh one per row re-queries settings (N+1).
        $pricing ??= new PricingService();
        $rate = $rateSdg ?? $pricing->getCurrentRateSdg();

        $priceAed = (int) ($arr['price_aed'] ?? 0);
        $priceSdg = isset($arr['price_sdg'])
            ? (int) $arr['price_sdg']
            : $pricing->convertAedToSdg($priceAed, $rate);

        return [
            'id'                => (int) ($arr['id'] ?? 0),
            'type'              => (string) ($arr['type'] ?? ''),
            'category_id'       => isset($arr['category_id']) ? (int) $arr['category_id'] : null,
            'brand_id'          => $brandId,
            'brand_name'        => $brandId ? ($brandNames[$brandId] ?? null) : null,
            'name'              => (string) ($arr['name'] ?? ''),
            'slug'              => (string) ($arr['slug'] ?? ''),
            'short_description' => $arr['short_description'] ?? null,
            'description'       => $arr['description'] ?? null,
            'condition'         => (string) ($arr['condition'] ?? ''),
            'price_aed'         => $priceAed,
            'compare_at_price'  => isset($arr['compare_at_price']) ? (int) $arr['compare_at_price'] : null,
            'price_sdg'         => $priceSdg,
            'final_price_sdg'   => $priceSdg,
            'price_rounding_step' => $pricing->getRoundingStepSdg(),
            'rate_sdg'          => $rate,
            'specs'             => is_string($arr['specs'] ?? null)
                ? json_decode($arr['specs'], true)
                : ($arr['specs'] ?? []),
            'subcategory'       => $arr['subcategory'] ?? null,
            'spec_data'         => is_string($arr['spec_data'] ?? null)
                ? (json_decode($arr['spec_data'], true) ?: new \stdClass())
                : ($arr['spec_data'] ?? new \stdClass()),
            'specs_legacy'      => is_string($arr['specs_legacy'] ?? null) ? json_decode($arr['specs_legacy'], true) : null,
            'status'            => !empty($arr['is_draft']) ? 'draft' : (!empty($arr['is_active']) ? 'published' : 'archived'),
            'condition_grade'   => $arr['condition_grade'] ?? null,
            'condition_notes'   => $arr['condition_notes'] ?? null,
            'warranty_days'     => isset($arr['warranty_days']) ? (int) $arr['warranty_days'] : null,
            'included_items'    => is_string($arr['included_items'] ?? null) ? (json_decode($arr['included_items'], true) ?: []) : ($arr['included_items'] ?? []),
            'sku'               => $arr['sku'] ?? null,
            'serial_number'     => $arr['serial_number'] ?? null,
            'private_notes'     => $arr['private_notes'] ?? null,
            'needs_review'      => (bool) ($arr['needs_review'] ?? false),
            'is_draft'          => (bool) ($arr['is_draft'] ?? false),
            'warranty_text'     => $arr['warranty_text'] ?? null,
            'stock_quantity'    => (int) ($arr['stock_quantity'] ?? 0),
            'is_active'         => (bool) ($arr['is_active'] ?? false),
            'is_featured'       => (bool) ($arr['is_featured'] ?? false),
            'created_at'        => isset($arr['created_at']) ? gmdate('Y-m-d\TH:i:s\Z', strtotime($arr['created_at'])) : null,
            'updated_at'        => isset($arr['updated_at']) ? gmdate('Y-m-d\TH:i:s\Z', strtotime($arr['updated_at'])) : null,
        ];
    }

    /**
     * Detail view for the admin form: the list shape plus the full gallery (so existing products can be edited).
     *
     * @param list<object|array> $images product_images rows ordered for display
     */
    public static function presentDetail(array|Product $data, array $images, ?int $rateSdg = null): array
    {
        $out = self::present($data, $rateSdg);
        $out['images'] = array_map(static function ($i): array {
            $i = is_array($i) ? $i : (method_exists($i, 'toArray') ? $i->toArray() : (array) $i);
            $variants = $i['variants'] ?? null;

            return [
                'id'         => (int) $i['id'],
                'path'       => $i['path'] ?? null,
                'thumb_path' => $i['thumb_path'] ?? null,
                'card_path'  => $i['card_path'] ?? null,
                'variants'   => is_string($variants) ? (json_decode($variants, true) ?: new \stdClass()) : ($variants ?: new \stdClass()),
                'focal_x'    => isset($i['focal_x']) ? (float) $i['focal_x'] : null,
                'focal_y'    => isset($i['focal_y']) ? (float) $i['focal_y'] : null,
                'alt'        => $i['alt'] ?? null,
                'is_primary' => (bool) ($i['is_primary'] ?? false),
                'sort_order' => (int) ($i['sort_order'] ?? 0),
            ];
        }, $images);

        return $out;
    }

    /**
     * Formats a collection of products for admin list view.
     */
    public static function presentCollection(array $items, ?int $rateSdg = null): array
    {
        $pricing = new PricingService();
        $rate = $rateSdg ?? $pricing->getCurrentRateSdg();

        $ids = [];
        foreach ($items as $item) {
            $a = is_array($item) ? $item : $item->toArray();
            if (!empty($a['brand_id'])) {
                $ids[] = (int) $a['brand_id'];
            }
        }
        $brandNames = self::brandNames(array_values(array_unique($ids)));

        return array_map(static fn($item) => self::present($item, $rate, $brandNames, $pricing), $items);
    }

    /**
     * @param list<int> $ids
     * @return array<int, string>
     */
    private static function brandNames(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach ((new \App\Models\BrandModel())->whereIn('id', $ids)->findAll() as $b) {
            $b = is_array($b) ? (object) $b : $b;
            $out[(int) $b->id] = (string) $b->name;
        }

        return $out;
    }
}
