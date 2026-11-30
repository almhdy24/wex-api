<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Outbox mail templates (app/Views/emails). One place for the group, the default state and the toggle rule,
 * see docs/HOSTING-LIMITS.md (email quota): only the cases marked default-on are sent until the owner enables more.
 */
enum EmailTemplate: string
{
    case Otp                      = 'otp';
    case AccountDeletionOtp       = 'account_deletion_otp';
    case OrderCreated             = 'order_created';
    case PaymentReceived          = 'payment_received';
    case PaymentApproved          = 'payment_approved';
    case PaymentRejected          = 'payment_rejected';
    case ReadyForPickup           = 'ready_for_pickup';
    case OutForDelivery           = 'out_for_delivery';
    case OrderCompleted           = 'order_completed';
    case OrderExpired             = 'order_expired';
    case LockWarning              = 'lock_warning';
    case AccountDeletionRequested = 'account_deletion_requested';
    case AccountDeletionCancelled = 'account_deletion_cancelled';
    case PaymentAccountsChanged   = 'payment_accounts_changed';

    /** Code mails: always sent, exempt from the caps, never listed as a toggle. */
    public function isCode(): bool
    {
        return $this === self::Otp || $this === self::AccountDeletionOtp;
    }

    public function group(): string
    {
        return match ($this) {
            self::Otp, self::AccountDeletionOtp, self::AccountDeletionRequested, self::AccountDeletionCancelled => 'account',
            self::PaymentAccountsChanged => 'admin',
            default => 'orders',
        };
    }

    public function defaultEnabled(): bool
    {
        return match ($this) {
            self::PaymentApproved, self::PaymentRejected, self::ReadyForPickup,
            self::AccountDeletionRequested, self::AccountDeletionCancelled => true,
            default => false,
        };
    }

    /** @return list<self> templates the admin can switch (everything except the code mails) */
    public static function toggleable(): array
    {
        return array_values(array_filter(self::cases(), static fn (self $t): bool => !$t->isCode()));
    }

    /** @return array<string,bool> */
    public static function defaults(): array
    {
        $out = [];
        foreach (self::toggleable() as $t) {
            $out[$t->value] = $t->defaultEnabled();
        }

        return $out;
    }
}
