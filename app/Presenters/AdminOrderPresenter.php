<?php

namespace App\Presenters;

use App\Entities\Order;
use App\Services\PaymentStateService;

/**
 * AdminOrderPresenter
 *
 * Full representation for admin and staff, including AED amounts,
 * exchange rate snapshots, item-level AED prices, customer contact, proofs, and payment state.
 */
class AdminOrderPresenter
{
    /**
     * Formats an order detail response for admin/staff.
     */
    public static function present(array|Order $order): array
    {
        $arr = is_array($order) ? $order : $order->toArray();

        $items = array_map(static function ($item) {
            $iArr = is_array($item) ? $item : $item->toArray();
            return [
                'id'             => (int) ($iArr['id'] ?? 0),
                'product_id'     => (int) ($iArr['product_id'] ?? 0),
                'name'           => (string) ($iArr['name'] ?? $iArr['product_name_snapshot'] ?? ''),
                'product_name'   => (string) ($iArr['name'] ?? $iArr['product_name_snapshot'] ?? ''),
                'type'           => (string) ($iArr['type'] ?? $iArr['product_type_snapshot'] ?? ''),
                'unit_price_aed' => (int) ($iArr['unit_price_aed'] ?? 0),
                'quantity'       => (int) ($iArr['quantity'] ?? 1),
                'line_total_aed' => (int) ($iArr['line_total_aed'] ?? 0),
                'unit_price_sdg' => (int) ($iArr['unit_price_sdg'] ?? 0),
                'line_total_sdg' => (int) ($iArr['line_total_sdg'] ?? 0),
            ];
        }, $arr['items'] ?? []);

        $timeline = array_map(static function ($event) {
            $eArr = is_array($event) ? $event : $event->toArray();
            $meta = $eArr['meta'] ?? null;
            if (is_string($meta)) {
                $meta = json_decode($meta, true);
            }
            return [
                'id'          => (int) ($eArr['id'] ?? 0),
                'from_status' => $eArr['from_status'] ?? null,
                'to_status'   => (string) ($eArr['to_status'] ?? ''),
                'status_text' => (string) ($eArr['status_text'] ?? ''),
                'type'        => (string) ($eArr['type'] ?? $eArr['event_type'] ?? 'status_changed'),
                'event_type'  => (string) ($eArr['event_type'] ?? $eArr['type'] ?? 'status_changed'),
                'actor_type'  => (string) ($eArr['actor_type'] ?? 'system'),
                'actor_name'  => $eArr['actor_name'] ?? null,
                'meta'        => $meta,
                'note'        => (string) ($eArr['note'] ?? ''),
                'created_at'  => $eArr['created_at'] ?? null,
            ];
        }, $arr['timeline'] ?? []);

        $rawProofs = $arr['proofs'] ?? $arr['payment_proofs'] ?? [];
        $proofs = array_map(static function ($p) {
            $pArr = is_array($p) ? $p : $p->toArray();
            return [
                'id'               => (int) ($pArr['id'] ?? 0),
                'status'           => (string) ($pArr['status'] ?? ''),
                'sender_name'      => $pArr['sender_name'] ?? null,
                'reference_number' => $pArr['reference_number'] ?? null,
                'review_note'      => $pArr['review_note'] ?? null,
                'image_url'        => (string) ($pArr['image_url'] ?? ''),
                'created_at'       => $pArr['created_at'] ?? null,
                'uploaded_at'      => $pArr['uploaded_at'] ?? $pArr['created_at'] ?? null,
                'reviewed_at'      => $pArr['reviewed_at'] ?? null,
            ];
        }, $rawProofs);

        $bankDetails = isset($arr['bank_details']) && is_array($arr['bank_details']) ? [
            'bank_name'           => (string) ($arr['bank_details']['bank_name'] ?? ''),
            'bank_account_name'   => (string) ($arr['bank_details']['bank_account_name'] ?? ''),
            'bank_account_number' => (string) ($arr['bank_details']['bank_account_number'] ?? ''),
            'amount_sdg'          => (int) ($arr['bank_details']['amount_sdg'] ?? ($arr['total_sdg'] ?? 0)),
            'order_number'        => (string) ($arr['bank_details']['order_number'] ?? ($arr['order_number'] ?? '')),
        ] : null;

        $customerName = (string) ($arr['customer']['name'] ?? $arr['customer_name'] ?? $arr['user']['name'] ?? $arr['delivery_name'] ?? $arr['customer_phone'] ?? $arr['delivery_phone'] ?? '');
        $customerPhone = (string) ($arr['customer']['phone'] ?? $arr['customer_phone'] ?? $arr['user']['phone'] ?? $arr['delivery_phone'] ?? '');

        $customerBlock = [
            'name'  => $customerName,
            'phone' => $customerPhone,
            'email' => $arr['customer']['email'] ?? $arr['user']['email'] ?? null,
        ];

        $paymentBlock = $arr['payment'] ?? PaymentStateService::computePaymentBlock($arr, $proofs);

        return [
            'order_number'                  => (string) ($arr['order_number'] ?? ''),
            'user_id'                       => isset($arr['user_id']) ? (int) $arr['user_id'] : null,
            'customer'                      => $customerBlock,
            'customer_name'                 => $customerName,
            'customer_phone'                => $customerPhone,
            'payment'                       => $paymentBlock,
            'proofs'                        => $proofs,
            'payment_proofs'                => $proofs,
            'status'                        => (string) ($arr['status'] ?? ''),
            'status_label'                  => (string) ($arr['status_label'] ?? ''),
            'delivery_type'                 => (string) ($arr['delivery_type'] ?? ''),
            'delivery_phone'                => $arr['delivery_phone'] ?? null,
            'delivery_address'              => $arr['delivery_address'] ?? null,
            'shipping_zone_name'            => $arr['shipping_zone_name'] ?? null,
            'customer_note'                 => $arr['customer_note'] ?? null,
            'rate_sdg_snapshot'             => (int) ($arr['rate_sdg_snapshot'] ?? 0),
            'app_discount_percent_snapshot' => (int) ($arr['app_discount_percent_snapshot'] ?? 0),
            'subtotal_aed'                  => (int) ($arr['subtotal_aed'] ?? 0),
            'subtotal_sdg'                  => (int) ($arr['subtotal_sdg'] ?? 0),
            'discount_sdg'                  => (int) ($arr['discount_sdg'] ?? 0),
            'coupon_code'                   => $arr['coupon_code'] ?? null,
            'coupon_discount_sdg'           => (int) ($arr['coupon_discount_sdg'] ?? 0),
            'delivery_fee_sdg'              => (int) ($arr['delivery_fee_sdg'] ?? 0),
            'shipping_fee_sdg'              => (int) ($arr['delivery_fee_sdg'] ?? 0),
            'total_sdg'                     => (int) ($arr['total_sdg'] ?? 0),
            'total_amount_sdg'              => (int) ($arr['total_sdg'] ?? 0),
            'lock_expires_at'               => $arr['lock_expires_at'] ?? null,
            'expires_at'                    => $arr['lock_expires_at'] ?? null,
            'seconds_remaining'             => (int) ($arr['seconds_remaining'] ?? 0),
            'courier_name'                  => $arr['courier_name'] ?? null,
            'courier_phone'                 => $arr['courier_phone'] ?? null,
            'cancelled_reason'              => $arr['cancelled_reason'] ?? null,
            'bank_details'                  => $bankDetails,
            'payment_accounts'              => $arr['payment_accounts'] ?? [],
            'payment_general_notes'         => (string) ($arr['payment_general_notes'] ?? ''),
            'items'                         => $items,
            'timeline'                      => $timeline,
            'notes'                         => array_values(array_map(static fn ($n) => [
                'id'          => (int) ($n['id'] ?? 0),
                'author_name' => $n['author_name'] ?? null,
                'text'        => (string) ($n['text'] ?? ''),
                'created_at'  => $n['created_at'] ?? null,
            ], $arr['notes'] ?? [])),
            'user'                          => $arr['user'] ?? null,
            'created_at'                    => $arr['created_at'] ?? null,
            'updated_at'                    => $arr['updated_at'] ?? null,
        ];
    }

    /**
     * Formats a single order item for admin list view.
     */
    public static function presentListItem(array|Order $order): array
    {
        $arr = is_array($order) ? $order : $order->toArray();

        $rawProofs = $arr['proofs'] ?? $arr['payment_proofs'] ?? [];
        $proofs = array_map(static function ($p) {
            $pArr = is_array($p) ? $p : $p->toArray();
            return [
                'id'               => (int) ($pArr['id'] ?? 0),
                'status'           => (string) ($pArr['status'] ?? ''),
                'sender_name'      => $pArr['sender_name'] ?? null,
                'reference_number' => $pArr['reference_number'] ?? null,
                'review_note'      => $pArr['review_note'] ?? null,
                'image_url'        => (string) ($pArr['image_url'] ?? ''),
                'created_at'       => $pArr['created_at'] ?? null,
                'uploaded_at'      => $pArr['uploaded_at'] ?? $pArr['created_at'] ?? null,
                'reviewed_at'      => $pArr['reviewed_at'] ?? null,
            ];
        }, $rawProofs);

        $customerName = (string) ($arr['customer']['name'] ?? $arr['customer_name'] ?? $arr['user']['name'] ?? $arr['delivery_name'] ?? $arr['customer_phone'] ?? $arr['delivery_phone'] ?? '');
        $customerPhone = (string) ($arr['customer']['phone'] ?? $arr['customer_phone'] ?? $arr['user']['phone'] ?? $arr['delivery_phone'] ?? '');

        $customerBlock = [
            'name'  => $customerName,
            'phone' => $customerPhone,
            'email' => $arr['customer']['email'] ?? $arr['user']['email'] ?? null,
        ];

        $paymentBlock = $arr['payment'] ?? PaymentStateService::computePaymentBlock($arr, $proofs);

        return [
            'id'                => isset($arr['id']) ? (int) $arr['id'] : null,
            'order_number'      => (string) ($arr['order_number'] ?? ''),
            'user_id'           => isset($arr['user_id']) ? (int) $arr['user_id'] : null,
            'customer'          => $customerBlock,
            'customer_name'     => $customerName,
            'customer_phone'    => $customerPhone,
            'payment'           => $paymentBlock,
            'amount'            => (int) ($arr['amount'] ?? $arr['total_sdg'] ?? 0),
            'expected_amount'   => (int) ($arr['expected_amount'] ?? $arr['total_sdg'] ?? 0),
            'payment_proofs'    => $proofs,
            'proofs'            => $proofs,
            'status'            => (string) ($arr['status'] ?? ''),
            'status_label'      => (string) ($arr['status_label'] ?? ''),
            'delivery_type'     => (string) ($arr['delivery_type'] ?? ''),
            'delivery_phone'    => $arr['delivery_phone'] ?? null,
            'rate_sdg_snapshot' => (int) ($arr['rate_sdg_snapshot'] ?? 0),
            'subtotal_aed'      => (int) ($arr['subtotal_aed'] ?? 0),
            'total_sdg'         => (int) ($arr['total_sdg'] ?? 0),
            'total_amount_sdg'  => (int) ($arr['total_sdg'] ?? 0),
            'lock_expires_at'   => $arr['lock_expires_at'] ?? null,
            'expires_at'        => $arr['lock_expires_at'] ?? null,
            'seconds_remaining' => (int) ($arr['seconds_remaining'] ?? 0),
            'created_at'        => $arr['created_at'] ?? null,
        ];
    }

    /**
     * Formats a collection of orders for admin list view.
     */
    public static function presentCollection(array $orders): array
    {
        return array_map(static fn($order) => self::presentListItem($order), $orders);
    }
}
