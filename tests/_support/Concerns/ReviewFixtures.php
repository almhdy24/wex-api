<?php

declare(strict_types=1);

namespace Tests\Support\Concerns;

use App\Entities\User;
use App\Models\UserModel;

/** Orders waiting for transfer review, plus staff/customer accounts, built straight in the test database. Needs StoreFixtures. */
trait ReviewFixtures
{
    protected function staffUser(string $email, string $role, string $name): User
    {
        $m = new UserModel();
        $u = $m->where('email', $email)->first();
        if (!$u) {
            $m->insert(new User(['name' => $name, 'email' => $email, 'role' => $role, 'is_active' => true]));
            $u = $m->where('email', $email)->first();
        }

        return $u;
    }

    /** @return array{no:string,id:int,proof:int,user:int} */
    protected function reviewOrder(int $userId, string $status = 'payment_review', string $proofStatus = 'pending', int $lockOffset = 3600): array
    {
        $db  = \Config\Database::connect();
        $now = gmdate('Y-m-d H:i:s');
        $no  = 'WEX-RV-' . strtoupper(bin2hex(random_bytes(4)));
        $db->table('orders')->insert([
            'order_number' => $no, 'user_id' => $userId, 'status' => $status, 'delivery_type' => 'pickup',
            'delivery_phone' => '0912345678', 'rate_sdg_snapshot' => 2950, 'app_discount_percent_snapshot' => 0,
            'subtotal_aed' => 500, 'subtotal_sdg' => 1475000, 'discount_sdg' => 0, 'delivery_fee_sdg' => 0,
            'total_sdg' => 1475000, 'lock_expires_at' => gmdate('Y-m-d H:i:s', time() + $lockOffset), 'created_at' => $now, 'updated_at' => $now,
        ]);
        $oid = (int) $db->insertID();
        $db->table('order_events')->insert([
            'order_id' => $oid, 'from_status' => null, 'to_status' => 'pending_payment', 'actor_user_id' => $userId,
            'event_type' => 'order_created', 'note' => 'تم إنشاء الطلب', 'created_at' => $now,
        ]);
        $db->table('payment_proofs')->insert(['order_id' => $oid, 'file_path' => 'uploads/proofs/none.jpg', 'status' => $proofStatus, 'created_at' => $now]);
        $pid = (int) $db->insertID();
        if ($status === 'payment_review') {
            $db->table('order_events')->insert([
                'order_id' => $oid, 'from_status' => 'pending_payment', 'to_status' => 'payment_review', 'actor_user_id' => $userId,
                'event_type' => 'payment_proof_uploaded', 'note' => 'قام العميل برفع إشعار التحويل البنكي للمراجعة', 'created_at' => $now,
            ]);
        }

        return ['no' => $no, 'id' => $oid, 'proof' => $pid, 'user' => $userId];
    }

    protected function eventCount(int $orderId, ?string $type = null): int
    {
        $b = \Config\Database::connect()->table('order_events')->where('order_id', $orderId);
        if ($type !== null) {
            $b->where('event_type', $type);
        }

        return $b->countAllResults();
    }
}
