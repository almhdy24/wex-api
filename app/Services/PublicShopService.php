<?php

declare(strict_types=1);

namespace App\Services;

use App\Libraries\CatalogCache;
use App\Models\ProductModel;
use App\Models\SettingModel;
use Config\Wex;

/**
 * The public shop profile (GET /shop and the shop snapshot). Exchange rate and bank details are strictly omitted.
 */
class PublicShopService
{
    public function __construct(private ?SettingModel $settingModel = null, private ?PricingService $pricingService = null)
    {
        $this->settingModel   ??= new SettingModel();
        $this->pricingService ??= new PricingService();
    }

    public function data(): array
    {
        $allSettings = $this->settingModel->findAll();
        $map = [];
        foreach ($allSettings as $s) {
            $map[$s->key] = $s->value;
        }

        $pricesUpdatedAt = $this->pricingService->getPricesUpdatedAt();

        $data = [
            'name'                    => $map['shop_name'] ?? 'ويكس تكنولوجي',
            'address'                 => $map['shop_address'] ?? '',
            'phone'                   => $map['shop_phone'] ?? '',
            'whatsapp'                => $map['shop_whatsapp'] ?? '',
            'working_hours'           => $map['working_hours'] ?? '',
            // Admin-editable but never sent: the storefront fell back to hard-coded values.
            'shop_map_link'           => $map['shop_map_link'] ?? '',
            // Optional JSON per ISO weekday: {"1":{"open":"09:00","close":"21:00"},"5":null}
            'store_hours'             => isset($map['store_hours']) ? (json_decode((string) $map['store_hours'], true) ?: null) : null,
            'footer_text'             => $map['footer_text'] ?? '',
            'social_facebook'         => $map['social_facebook'] ?? '',
            'social_instagram'        => $map['social_instagram'] ?? '',
            'lock_hours'              => isset($map['lock_hours']) ? (int) $map['lock_hours'] : 4,
            'app_discount_percent'    => isset($map['app_discount_percent']) ? (int) $map['app_discount_percent'] : 3,
            // the price grid the order total is rounded to: the storefront cart mirrors the server's discount rule with it
            'price_rounding_step'     => $this->pricingService->getRoundingStepSdg(),
            'prices_updated_at'       => $pricesUpdatedAt,
            'orders_enabled'          => \App\Services\SettingService::isOn($map['orders_enabled'] ?? null, true),
            'orders_disabled_message' => $map['orders_disabled_message'] ?? 'استقبال الطلبات متوقف مؤقتًا.',
            'recent_purchases_enabled' => \App\Services\SettingService::recentPurchasesOn($map),
            'ticker_enabled'          => \App\Services\SettingService::recentPurchasesOn($map),
            'delivery_notes'          => $map['delivery_notes'] ?? ($map['extra_delivery_note'] ?? ''),
            'extra_delivery_note'     => $map['extra_delivery_note'] ?? ($map['delivery_notes'] ?? null),
            'policy_inspection_title' => $map['policy_inspection_title'] ?? '',
            'policy_inspection'       => $map['policy_inspection'] ?? ($map['inspection_note'] ?? ''),
            'inspection_note'         => $map['inspection_note'] ?? ($map['policy_inspection'] ?? null),
            'policy_pickup'           => $map['policy_pickup'] ?? '',
            'policy_return'           => \App\Services\SettingService::returnPolicy($map['policy_return'] ?? ($map['returns_note'] ?? '')),
            'returns_note'            => \App\Services\SettingService::returnPolicy($map['returns_note'] ?? ($map['policy_return'] ?? '')),
        ];

        // One grouped read instead of downloading a product page for every home tile.
        $data['type_counts'] = CatalogCache::remember('type_counts', 'all', static function (): array {
            $counts = array_fill_keys(Wex::PRODUCT_TYPES, 0);
            $rows = (new ProductModel())->asArray()
                ->select('type, COUNT(*) AS total')
                ->where('is_active', 1)
                ->groupBy('type')
                ->findAll();
            foreach ($rows as $row) {
                if (isset($counts[$row['type']])) {
                    $counts[$row['type']] = (int) $row['total'];
                }
            }

            return $counts;
        });

        return $data;
    }
}
