<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\AccountDeletionStatus;
use App\Models\AccountDataModel;

/** Right of access: the user's own data as plain JSON. Never includes hashes, tokens, push keys or other people's rows. */
class AccountExportService
{
    public function __construct(protected ?AccountDataModel $data = null)
    {
        $this->data ??= new AccountDataModel();
    }

    /** @return array<string,mixed> */
    public function export(int $userId): array
    {
        $r = $this->data->exportRows($userId);
        $u = $r['user'] ?? [];

        $addresses = [];
        foreach ($r['orders'] as $o) {
            $addr = trim((string) ($o['delivery_address'] ?? ''));
            if ($addr === '') {
                continue;
            }
            $key = md5($addr . '|' . ($o['delivery_phone'] ?? ''));
            $addresses[$key] ??= ['address' => $addr, 'phone' => (string) ($o['delivery_phone'] ?? ''), 'last_used_at' => AccountDeletionService::iso($o['created_at'] ?? null)];
        }

        $p = $r['prefs'] ?? null;

        return [
            'generated_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'profile'      => [
                'id'                  => (int) ($u['id'] ?? $userId),
                'name'                => $u['name'] ?? null,
                'email'               => $u['email'] ?? null,
                'phone'               => $u['phone'] ?? null,
                'role'                => $u['role'] ?? null,
                'avatar_url'          => $u['avatar_url'] ?? null,
                'google_linked'       => (bool) ($u['google_linked'] ?? false),
                'email_verified'      => !empty($u['email_verified_at']),
                'email_notifications' => (bool) ($u['email_notifications'] ?? false),
                'last_login_at'       => AccountDeletionService::iso($u['last_login_at'] ?? null),
                'created_at'          => AccountDeletionService::iso($u['created_at'] ?? null),
            ],
            'deletion'     => [
                'status'       => AccountDeletionStatus::of($u['deletion_requested_at'] ?? null, null)->value,
                'requested_at' => AccountDeletionService::iso($u['deletion_requested_at'] ?? null),
                'scheduled_at' => AccountDeletionService::iso($u['deletion_scheduled_at'] ?? null),
            ],
            'orders'       => array_map(static fn (array $o): array => [
                'order_number'        => (string) $o['order_number'],
                'status'              => (string) $o['status'],
                'delivery_type'       => (string) $o['delivery_type'],
                'items_count'         => (int) $o['items_count'],
                'subtotal_sdg'        => (int) $o['subtotal_sdg'],
                'discount_sdg'        => (int) $o['discount_sdg'],
                'delivery_fee_sdg'    => (int) $o['delivery_fee_sdg'],
                'coupon_code'         => $o['coupon_code'] ?? null,
                'coupon_discount_sdg' => (int) ($o['coupon_discount_sdg'] ?? 0),
                'total_sdg'           => (int) $o['total_sdg'],
                'customer_note'       => $o['customer_note'] ?? null,
                'created_at'          => AccountDeletionService::iso($o['created_at'] ?? null),
            ], $r['orders']),
            'addresses'    => array_values($addresses),
            'wishlist'     => array_map(static fn (array $w): array => [
                'product_id' => (int) $w['product_id'], 'name' => $w['name'] ?? null, 'slug' => $w['slug'] ?? null,
                'added_at'   => AccountDeletionService::iso($w['created_at'] ?? null),
            ], $r['wishlist']),
            'alerts'       => array_map(static fn (array $a): array => [
                'product_id'   => (int) $a['product_id'], 'name' => $a['name'] ?? null, 'type' => (string) $a['type'],
                'target_price' => isset($a['target_price']) ? (int) $a['target_price'] : null,
                'created_at'   => AccountDeletionService::iso($a['created_at'] ?? null),
                'notified_at'  => AccountDeletionService::iso($a['notified_at'] ?? null),
            ], $r['alerts']),
            'notification_preferences' => $p === null ? null : array_map(static fn ($v): bool => (bool) $v, $p),
        ];
    }
}
