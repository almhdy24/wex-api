<?php

declare(strict_types=1);

namespace Tests\Support\Concerns;

use App\Entities\User;

/** Test helper: fills every table that holds personal data of one user, so purge tests can assert emptiness. */
trait SeedsAccountFootprint
{
    /** Removes leftovers of an earlier run (the shared testing sqlite is not refreshed between runs). */
    protected function wipeFootprint(string $email, string $tag): void
    {
        $db = \Config\Database::connect();
        $db->table('orders')->where('order_number', 'WX-' . strtoupper($tag))->delete();
        $db->table('coupons')->where('code', 'C' . strtoupper($tag))->delete();
        $db->table('users')->where('email', $email)->delete();
    }

    /** @return array{user_id:int,email:string,order_ids:list<int>,proof_file:string,proof_rel:string,notification_ids:list<int>} */
    protected function seedFootprint(User $u, string $tag): array
    {
        $db    = \Config\Database::connect();
        $now   = gmdate('Y-m-d H:i:s');
        $uid   = (int) $u->id;
        $email = (string) $u->email;
        $pid   = (int) $db->table('products')->select('id')->get()->getRow()->id;

        $db->table('users')->where('id', $uid)->update(['phone' => '0912345678', 'google_id' => 'g-' . $tag, 'avatar_url' => 'https://x.example/a.jpg']);

        $db->table('orders')->insert([
            'order_number' => 'WX-' . strtoupper($tag), 'user_id' => $uid, 'status' => 'completed', 'delivery_type' => 'delivery',
            'delivery_address' => 'الخرطوم، شارع ' . $tag, 'delivery_phone' => '0912345678', 'customer_note' => 'ملاحظة خاصة ' . $tag,
            'rate_sdg_snapshot' => 3000, 'subtotal_aed' => 100, 'subtotal_sdg' => 300000, 'discount_sdg' => 9000, 'delivery_fee_sdg' => 5000,
            'total_sdg' => 296000, 'lock_expires_at' => $now, 'courier_name' => 'مندوب', 'courier_phone' => '0999999999',
            'cancelled_reason' => 'سبب', 'idempotency_key' => 'idem-' . $tag, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $oid = (int) $db->insertID();
        $db->table('order_items')->insert(['order_id' => $oid, 'product_id' => $pid, 'product_name_snapshot' => 'منتج', 'product_type_snapshot' => 'laptop',
            'unit_price_aed' => 100, 'quantity' => 1, 'line_total_aed' => 100, 'unit_price_sdg' => 300000, 'line_total_sdg' => 300000]);
        $db->table('order_events')->insert(['order_id' => $oid, 'to_status' => 'completed', 'actor_user_id' => $uid, 'note' => 'ملاحظة ' . $tag, 'created_at' => $now]);

        $rel  = 'uploads/proofs/test_' . $tag . '.jpg';
        $abs  = WRITEPATH . $rel;
        if (!is_dir(dirname($abs))) {
            mkdir(dirname($abs), 0775, true);
        }
        file_put_contents($abs, 'fake-image-' . $tag);
        $db->table('payment_proofs')->insert(['order_id' => $oid, 'file_path' => $rel, 'sender_name' => 'مرسل ' . $tag, 'reference_number' => 'REF' . $tag, 'status' => 'pending', 'created_at' => $now]);

        $db->table('refresh_tokens')->insert(['user_id' => $uid, 'family_id' => 'f' . $tag, 'token_hash' => hash('sha256', $tag), 'user_agent' => 'UA', 'ip' => '10.0.0.1', 'expires_at' => $now, 'created_at' => $now]);
        $db->table('push_subscriptions')->insert(['user_id' => $uid, 'platform' => 'web', 'provider' => 'webpush', 'endpoint_or_token' => 'https://push/' . $tag, 'endpoint_hash' => hash('sha256', 'e' . $tag), 'keys_json' => '{"p256dh":"k"}', 'is_active' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $subId = (int) $db->insertID();
        $db->table('notifications')->insert(['user_id' => $uid, 'type' => 'order_created', 'title' => 'طلب ' . $tag, 'body' => 'نص', 'order_id' => $oid, 'created_at' => $now]);
        $nid = (int) $db->insertID();
        $db->table('push_outbox')->insert(['notification_id' => $nid, 'subscription_id' => $subId, 'status' => 'pending', 'payload_json' => '{"t":"x"}', 'created_at' => $now]);
        $db->table('notification_preferences')->insert(['user_id' => $uid, 'order_updates' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $db->table('wishlist_items')->insert(['user_id' => $uid, 'product_id' => $pid, 'created_at' => $now]);
        $db->table('product_alerts')->insert(['user_id' => $uid, 'product_id' => $pid, 'type' => 'back_in_stock', 'created_at' => $now]);
        $db->table('otp_codes')->insert(['email' => strtolower($email), 'code_hash' => 'h', 'expires_at' => $now, 'ip' => '10.0.0.1', 'created_at' => $now]);
        $db->table('otp_codes')->insert(['email' => 'delete:' . strtolower($email), 'code_hash' => 'h', 'expires_at' => $now, 'ip' => '10.0.0.1', 'created_at' => $now]);
        $db->table('email_outbox')->insert(['user_id' => $uid, 'to_email' => $email, 'subject' => 's', 'template' => 'otp', 'payload' => '{"user_name":"x"}', 'status' => 'sent', 'created_at' => $now]);
        $db->table('email_outbox')->insert(['user_id' => null, 'to_email' => $email, 'subject' => 's', 'template' => 'otp', 'payload' => '{}', 'status' => 'pending', 'created_at' => $now]);
        $db->table('coupons')->insert(['code' => 'C' . strtoupper($tag), 'type' => 'percent', 'value' => 5, 'used_count' => 1, 'active' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $cid = (int) $db->insertID();
        $db->table('coupon_redemptions')->insert(['coupon_id' => $cid, 'user_id' => $uid, 'order_id' => $oid, 'amount_sdg' => 9000, 'created_at' => $now]);
        $db->table('audit_logs')->insert(['user_id' => $uid, 'action' => 'reviewer_login', 'entity' => 'user', 'entity_id' => $uid, 'details' => json_encode(['email' => $email]), 'ip' => '10.0.0.1', 'created_at' => $now]);

        return ['user_id' => $uid, 'email' => $email, 'order_ids' => [$oid], 'proof_file' => $abs, 'proof_rel' => $rel, 'notification_ids' => [$nid]];
    }

    /** Row counts of every personal-data table for one user (all must be 0 after a purge). @return array<string,int> */
    protected function footprintCounts(array $f): array
    {
        $db  = \Config\Database::connect();
        $uid = $f['user_id'];
        $em  = strtolower($f['email']);
        $c   = static fn (string $t, string $col, $v): int => (int) $db->table($t)->where($col, $v)->countAllResults();

        return [
            'refresh_tokens'           => $c('refresh_tokens', 'user_id', $uid),
            'push_subscriptions'       => $c('push_subscriptions', 'user_id', $uid),
            'push_outbox'              => (int) $db->table('push_outbox')->whereIn('notification_id', $f['notification_ids'])->countAllResults(),
            'notifications'            => $c('notifications', 'user_id', $uid),
            'notification_preferences' => $c('notification_preferences', 'user_id', $uid),
            'wishlist_items'           => $c('wishlist_items', 'user_id', $uid),
            'product_alerts'           => $c('product_alerts', 'user_id', $uid),
            'otp_codes'                => (int) $db->table('otp_codes')->whereIn('email', [$em, 'delete:' . $em])->countAllResults(),
            'email_outbox'             => (int) $db->table('email_outbox')->groupStart()->where('user_id', $uid)->orWhere('to_email', $f['email'])->groupEnd()->countAllResults(),
            'coupon_redemptions'       => $c('coupon_redemptions', 'user_id', $uid),
            'payment_proofs'           => (int) $db->table('payment_proofs')->whereIn('order_id', $f['order_ids'])->countAllResults(),
            'audit_logs'               => $c('audit_logs', 'user_id', $uid),
        ];
    }
}
