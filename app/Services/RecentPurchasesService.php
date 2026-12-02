<?php

namespace App\Services;

use App\Exceptions\NotFoundException;
use App\Exceptions\ValidationFailedException;
use App\Models\OrderModel;
use Config\Database;
use Config\Wex;

class RecentPurchasesService
{
    protected OrderModel $orders;
    protected SettingService $settings;
    protected AuditLogService $auditLogs;

    public function __construct(
        ?OrderModel $orders = null,
        ?SettingService $settings = null,
        ?AuditLogService $auditLogs = null
    ) {
        $this->orders    = $orders ?? new OrderModel();
        $this->settings  = $settings ?? new SettingService();
        $this->auditLogs = $auditLogs ?? new AuditLogService();
    }

    /**
     * Public recent purchases feed. Every entry is derived from a real order whose payment is confirmed
     * (Wex::RECENT_PURCHASE_STATUSES); there is no free-text entry anywhere. Off unless recent_purchases_enabled.
     * STRICTLY anonymised: label ("عميل من {shipping area}" or just "عميل"), product_name, thumbnail, purchased_at.
     * Never a name, phone, email, address text or order number.
     *
     * @return array<int, array{label: string, product_name: string, thumbnail: ?string, purchased_at: string}>
     */
    public function getRecentPurchases(): array
    {
        if (!$this->enabled()) {
            return [];
        }

        $since = gmdate('Y-m-d H:i:s', strtotime('-30 days'));
        $rows  = $this->eligibleQuery()
            ->select('shipping_zones.state_name_ar as area')
            ->where('orders.ticker_hidden', 0)
            ->where('orders.updated_at >=', $since)
            ->orderBy('orders.updated_at', 'DESC')
            ->limit(40)
            ->get()->getResultArray();

        $result = [];
        $seen   = [];
        foreach ($rows as $row) {
            if (isset($seen[$row['order_id']])) {
                continue; // one entry per order
            }
            $seen[$row['order_id']] = true;
            $area     = trim((string) ($row['area'] ?? ''));
            $result[] = [
                'label'        => $area !== '' ? 'عميل من ' . $area : 'عميل',
                'product_name' => (string) $row['product_name'],
                'thumbnail'    => !empty($row['thumbnail']) ? (string) $row['thumbnail'] : null,
                'purchased_at' => gmdate('Y-m-d\TH:i:s\Z', strtotime($row['purchased_at'])),
            ];
            if (count($result) >= 8) {
                break;
            }
        }

        return $result;
    }

    public function enabled(): bool
    {
        return SettingService::recentPurchasesOn([
            SettingService::RECENT_PURCHASES_KEY => $this->settings->get(SettingService::RECENT_PURCHASES_KEY),
            'ticker_enabled'                     => $this->settings->get('ticker_enabled'),
        ]);
    }

    /** Orders joined with their first item, product image and shipping area; only eligible statuses. */
    private function eligibleQuery(): \CodeIgniter\Database\BaseBuilder
    {
        return Database::connect()->table('orders')
            ->select('orders.id as order_id, order_items.product_name_snapshot as product_name, orders.updated_at as purchased_at, COALESCE(product_images.thumb_path, product_images.path) as thumbnail')
            ->join('order_items', 'order_items.order_id = orders.id', 'inner')
            ->join('product_images', 'product_images.product_id = order_items.product_id AND product_images.is_primary = 1', 'left')
            ->join('shipping_zones', 'shipping_zones.id = orders.shipping_zone_id', 'left')
            ->whereIn('orders.status', Wex::RECENT_PURCHASE_STATUSES);
    }

    /**
     * Admin view of the eligible orders behind the feed (order_id is always present: the feed has no other source).
     */
    public function getEligibleOrdersForAdmin(): array
    {
        $since = gmdate('Y-m-d H:i:s', strtotime('-30 days'));

        return $this->eligibleQuery()
            ->select('orders.order_number, orders.status, orders.ticker_hidden, orders.updated_at as completed_at')
            ->where('orders.updated_at >=', $since)
            ->orderBy('orders.updated_at', 'DESC')
            ->limit(50)
            ->get()->getResultArray();
    }

    /**
     * Toggle hide status for an order.
     */
    public function toggleHide(int $orderId, int $userId, ?string $ip = null): bool
    {
        $order = $this->orders->find($orderId);
        if (!$order) {
            throw new NotFoundException('الطلب المطلوب غير موجود.');
        }
        if (!in_array($order->status, Wex::RECENT_PURCHASE_STATUSES, true)) {
            throw new ValidationFailedException(['order' => 'هذا الطلب غير مؤكد ولا يظهر في شريط المشتريات.']);
        }

        $newHidden = $order->ticker_hidden ? 0 : 1;
        $this->orders->update($orderId, ['ticker_hidden' => $newHidden]);

        $this->auditLogs->log(
            userId: $userId,
            action: 'recent_purchase_visibility_toggled',
            entity: 'order',
            entityId: $orderId,
            details: [
                'order_number'  => $order->order_number,
                'ticker_hidden' => $newHidden,
            ],
            ip: $ip
        );

        return (bool) $newHidden;
    }

    /**
     * Update the recent_purchases_enabled setting (the retired name ticker_enabled maps onto it).
     */
    public function updateSettings(bool $enabled, int $userId, ?string $ip = null): void
    {
        $val = $enabled ? '1' : '0';
        $this->settings->set(SettingService::RECENT_PURCHASES_KEY, $val);

        $this->auditLogs->log(
            userId: $userId,
            action: 'ticker_settings_updated',
            entity: 'setting',
            entityId: null,
            details: [SettingService::RECENT_PURCHASES_KEY => $val],
            ip: $ip
        );
    }
}
