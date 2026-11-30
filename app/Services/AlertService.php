<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\AlertType;
use App\Exceptions\ConflictException;
use App\Exceptions\NotFoundException;
use App\Exceptions\ValidationFailedException;
use App\Models\ProductAlertModel;
use App\Models\ProductModel;

/**
 * Back-in-stock and price-drop alerts. One row per (user, product, type); a row notifies at most once
 * (claimed with a conditional UPDATE, so the product hook and the cron sweep can race safely).
 * Customer-visible amounts are SDG only.
 */
class AlertService
{
    public const MAX_PER_USER = 50;

    public function __construct(
        protected ?ProductAlertModel $alerts = null,
        protected ?ProductModel $products = null,
        protected ?PricingService $pricing = null,
        protected ?NotificationService $notifications = null
    ) {
        $this->alerts   ??= new ProductAlertModel();
        $this->products ??= new ProductModel();
        $this->pricing  ??= new PricingService();
    }

    /** @return list<array<string,mixed>> */
    public function list(int $userId): array
    {
        $rows = $this->alerts->listFor($userId, self::MAX_PER_USER);
        $names = [];
        $ids = array_values(array_unique(array_map(static fn ($r) => (int) $r['product_id'], $rows)));
        if ($ids !== []) {
            foreach ($this->products->select('id, name, slug')->whereIn('id', $ids)->findAll() as $p) {
                $names[(int) $p->id] = ['name' => (string) $p->name, 'slug' => (string) $p->slug];
            }
        }

        return array_map(static fn ($r) => [
            'id'           => (int) $r['id'],
            'product_id'   => (int) $r['product_id'],
            'product_name' => $names[(int) $r['product_id']]['name'] ?? null,
            'product_slug' => $names[(int) $r['product_id']]['slug'] ?? null,
            'type'         => (string) $r['type'],
            'target_price_sdg' => $r['target_price'] !== null ? (int) $r['target_price'] : null,
            'created_at'   => $r['created_at'],
            'notified_at'  => $r['notified_at'],
        ], $rows);
    }

    /** @return array<string,mixed> the alert (created, or the existing one re-armed) */
    public function create(int $userId, int $productId, AlertType $type, ?int $targetPriceSdg): array
    {
        $p = $this->products->find($productId);
        if (!$p || !$p->is_active) {
            throw new NotFoundException(lang('Store.product_unavailable'));
        }
        if ($type === AlertType::BackInStock && (int) $p->stock_quantity > 0) {
            throw new ValidationFailedException(['product_id' => lang('Store.alert_in_stock_now')]);
        }
        if ($type === AlertType::PriceDrop && $targetPriceSdg !== null
            && $targetPriceSdg >= $this->pricing->convertAedToSdg((int) $p->price_aed)) {
            throw new ValidationFailedException(['target_price' => lang('Store.alert_target_above')]);
        }

        $existing = $this->alerts->where(['user_id' => $userId, 'product_id' => $productId, 'type' => $type->value])->first();
        $fields = [
            'target_price'       => $targetPriceSdg,
            'baseline_price_aed' => (int) $p->price_aed,
            'notified_at'        => null,
        ];
        if ($existing) {
            $this->alerts->update((int) $existing['id'], $fields);
            $id = (int) $existing['id'];
        } else {
            if (count($this->alerts->listFor($userId, self::MAX_PER_USER + 1)) >= self::MAX_PER_USER) {
                throw new ConflictException(lang('Store.alert_limit', [self::MAX_PER_USER]));
            }
            try {
                $id = (int) $this->alerts->insert($fields + [
                    'user_id' => $userId, 'product_id' => $productId, 'type' => $type->value, 'created_at' => gmdate('Y-m-d H:i:s'),
                ]);
            } catch (\Throwable $e) {
                $again = $this->alerts->where(['user_id' => $userId, 'product_id' => $productId, 'type' => $type->value])->first();
                if (!$again) {
                    throw $e;
                }
                $id = (int) $again['id'];
            }
        }
        foreach ($this->list($userId) as $a) {
            if ($a['id'] === $id) {
                return $a;
            }
        }
        throw new NotFoundException();
    }

    /** IDOR-safe: only the owner's row can be deleted; anything else is a 404. */
    public function delete(int $userId, int $alertId): void
    {
        $row = $this->alerts->where(['id' => $alertId, 'user_id' => $userId])->first();
        if (!$row) {
            throw new NotFoundException(lang('Store.alert_not_found'));
        }
        $this->alerts->delete($alertId);
    }

    /** Product-update hook: checks only this product's pending alerts. Never throws. */
    public function dispatchForProduct(int $productId): int
    {
        try {
            return $this->dispatch($this->alerts->pending($productId, 500));
        } catch (\Throwable $e) {
            log_message('warning', 'alert dispatch failed for product {id}: {msg}', ['id' => $productId, 'msg' => $e->getMessage()]);
            return 0;
        }
    }

    /** Cron sweep (stock returned through cancellations/expiry/imports, price edits that bypassed the hook). */
    public function sweep(int $limit = 200): int
    {
        return $this->dispatch($this->alerts->pending(null, $limit));
    }

    /** @param list<array<string,mixed>> $rows */
    private function dispatch(array $rows): int
    {
        $sent = 0;
        foreach ($rows as $r) {
            $type = AlertType::tryFrom((string) $r['type']);
            if ($type === null || !$this->isTriggered($type, $r)) {
                continue;
            }
            $now = gmdate('Y-m-d H:i:s');
            if (!$this->alerts->claim((int) $r['id'], $now)) {
                continue; // another worker already notified this alert
            }
            try {
                $this->notify($type, $r);
                $sent++;
            } catch (\Throwable $e) {
                $this->alerts->release((int) $r['id']);
                log_message('warning', 'alert {id} notify failed: {msg}', ['id' => $r['id'], 'msg' => $e->getMessage()]);
            }
        }

        return $sent;
    }

    /** @param array<string,mixed> $r */
    private function isTriggered(AlertType $type, array $r): bool
    {
        if ($type === AlertType::BackInStock) {
            return (int) $r['stock_quantity'] > 0;
        }
        if ($r['target_price'] !== null) {
            return $this->pricing->convertAedToSdg((int) $r['price_aed']) <= (int) $r['target_price'];
        }

        return $r['baseline_price_aed'] !== null && (int) $r['price_aed'] < (int) $r['baseline_price_aed'];
    }

    /** @param array<string,mixed> $r */
    private function notify(AlertType $type, array $r): void
    {
        $tpl = \Config\PushTemplates::render($type->notificationType(), [
            'product_name' => (string) $r['name'],
            'price_sdg'    => number_format($this->pricing->convertAedToSdg((int) $r['price_aed'])),
        ]);
        ($this->notifications ??= new NotificationService())->notify(
            userId: (int) $r['user_id'],
            type: $type->notificationType(),
            title: $tpl['title'],
            body: $tpl['body'],
            pushOptions: ['url' => '/products/' . $r['slug'], 'tag' => 'alert-' . $r['id']]
        );
    }
}
