<?php

declare(strict_types=1);

namespace App\Libraries;

/**
 * The one list of order timeline event types.
 *
 * Stored names (`order_events.event_type`, the STORED_* constants) are never renamed: rows already hold them.
 * Admin clients read the canonical name through canonical() / the timeline `type` field; `event_type` keeps the
 * stored name. A new STORED_* constant needs a LEGACY entry, and a new order status needs a STATUS_TYPE entry:
 * tests/feature/OrderEventTypesTest.php fails otherwise.
 */
final class OrderEventTypes
{
    // Canonical names (what the admin timeline shows as `type`).
    public const ORDER_CREATED      = 'order_created';
    public const PRICE_LOCKED       = 'price_locked';      // reserved: the lock is part of order_created and of lock_extended, no separate event is written yet
    public const LOCK_EXTENDED      = 'lock_extended';
    public const TRANSFER_UPLOADED  = 'transfer_uploaded';
    public const TRANSFER_APPROVED  = 'transfer_approved';
    public const TRANSFER_REJECTED  = 'transfer_rejected';
    public const PREPARING          = 'preparing';
    public const READY_FOR_PICKUP   = 'ready_for_pickup';
    public const OUT_FOR_DELIVERY   = 'out_for_delivery';
    public const COURIER_ASSIGNED   = 'courier_assigned';
    public const DELIVERED          = 'delivered';
    public const CANCELLED          = 'cancelled';
    public const EXPIRED            = 'expired';
    public const ORDER_RESET        = 'order_reset';
    public const NOTE_ADDED         = 'note_added';
    public const STATUS_CHANGED     = 'status_changed';    // a generic transition that has no more specific name

    /** @var list<string> */
    public const CANONICAL = [
        self::ORDER_CREATED, self::PRICE_LOCKED, self::LOCK_EXTENDED, self::TRANSFER_UPLOADED, self::TRANSFER_APPROVED,
        self::TRANSFER_REJECTED, self::PREPARING, self::READY_FOR_PICKUP, self::OUT_FOR_DELIVERY, self::COURIER_ASSIGNED,
        self::DELIVERED, self::CANCELLED, self::EXPIRED, self::ORDER_RESET, self::NOTE_ADDED, self::STATUS_CHANGED,
    ];

    // Stored names: written by services (OrderService, PaymentProofService, IntegrityService).
    public const STORED_ORDER_CREATED          = 'order_created';
    public const STORED_ORDER_EXPIRED          = 'order_expired';
    public const STORED_STATUS_CHANGED         = 'status_changed';
    public const STORED_LOCK_EXTENDED          = 'lock_extended';
    public const STORED_INTERNAL_NOTE          = 'internal_note';
    public const STORED_ORPHAN_ORDER_RESET     = 'orphan_order_reset';
    public const STORED_ORPHAN_ORDER_EXPIRED   = 'orphan_order_expired';
    public const STORED_PAYMENT_PROOF_UPLOADED = 'payment_proof_uploaded';
    public const STORED_PAYMENT_PROOF_REPLACED = 'payment_proof_replaced';
    public const STORED_PAYMENT_APPROVED       = 'payment_approved';
    public const STORED_PAYMENT_REJECTED       = 'payment_rejected';
    // Stored names that only exist in older rows or seed data.
    public const STORED_PAYMENT_PROOF_APPROVED = 'payment_proof_approved';
    public const STORED_ORDER_CANCELLED        = 'order_cancelled';
    public const STORED_ORDER_COMPLETED        = 'order_completed';
    public const STORED_COURIER_ASSIGNED       = 'courier_assigned';

    /** stored event_type => canonical type
     * @var array<string,string> */
    public const LEGACY = [
        self::STORED_ORDER_CREATED          => self::ORDER_CREATED,
        self::STORED_ORDER_EXPIRED          => self::EXPIRED,
        self::STORED_STATUS_CHANGED         => self::STATUS_CHANGED,
        self::STORED_LOCK_EXTENDED          => self::LOCK_EXTENDED,
        self::STORED_INTERNAL_NOTE          => self::NOTE_ADDED,
        self::STORED_ORPHAN_ORDER_RESET     => self::ORDER_RESET,
        self::STORED_ORPHAN_ORDER_EXPIRED   => self::EXPIRED,
        self::STORED_PAYMENT_PROOF_UPLOADED => self::TRANSFER_UPLOADED,
        self::STORED_PAYMENT_PROOF_REPLACED => self::TRANSFER_UPLOADED,
        self::STORED_PAYMENT_APPROVED       => self::TRANSFER_APPROVED,
        self::STORED_PAYMENT_PROOF_APPROVED => self::TRANSFER_APPROVED,
        self::STORED_PAYMENT_REJECTED       => self::TRANSFER_REJECTED,
        self::STORED_ORDER_CANCELLED        => self::CANCELLED,
        self::STORED_ORDER_COMPLETED        => self::DELIVERED,
        self::STORED_COURIER_ASSIGNED       => self::COURIER_ASSIGNED,
    ];

    /** order status => canonical type of a generic `status_changed` event that moves the order into it
     * @var array<string,string> */
    public const STATUS_TYPE = [
        'pending_payment'  => self::STATUS_CHANGED,
        'payment_review'   => self::TRANSFER_UPLOADED,
        'confirmed'        => self::PREPARING,
        'ready_for_pickup' => self::READY_FOR_PICKUP,
        'out_for_delivery' => self::OUT_FOR_DELIVERY,
        'completed'        => self::DELIVERED,
        'cancelled'        => self::CANCELLED,
        'expired'          => self::EXPIRED,
    ];

    /** Canonical type of a stored event. Unknown or empty stored names fall back to the target status. */
    public static function canonical(?string $storedType, ?string $toStatus = null): string
    {
        $stored = (string) $storedType;
        if ($stored === '' || $stored === self::STORED_STATUS_CHANGED) {
            return self::STATUS_TYPE[(string) $toStatus] ?? self::STATUS_CHANGED;
        }

        return self::LEGACY[$stored] ?? (self::STATUS_TYPE[(string) $toStatus] ?? self::STATUS_CHANGED);
    }

    /** customer | system | staff, from the actor's role (null actor = system). */
    public static function actorType(?string $role, bool $hasActor): string
    {
        if (!$hasActor) {
            return 'system';
        }

        return in_array($role, ['staff', 'admin'], true) ? 'staff' : ($role === 'customer' ? 'customer' : 'system');
    }
}
