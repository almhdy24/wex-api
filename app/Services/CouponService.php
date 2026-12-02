<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\CouponRejection;
use App\Enums\CouponType;
use App\Exceptions\ConflictException;
use App\Exceptions\NotFoundException;
use App\Exceptions\ValidationFailedException;
use App\Models\CouponModel;
use App\Models\CouponRedemptionModel;

/**
 * Server-authoritative coupons.
 *
 * Money rules (all whole SDG): min_total is compared with the cart subtotal; the discount applies to the amount
 * payable after the app discount (subtotal - app discount) and never takes it to zero.
 *
 * Concurrency: redeem() must run inside the order transaction. Its first statement is a conditional UPDATE of the
 * coupon row (used_count + 1 while below max_uses), which takes the row write lock until commit; every later
 * check (window, min total, per-user count) therefore runs serialized against other redeemers of the same coupon,
 * and a rollback of the order releases the use automatically. Cancelled/expired orders give the use back.
 */
class CouponService
{
    public function __construct(
        protected ?CouponModel $coupons = null,
        protected ?CouponRedemptionModel $redemptions = null
    ) {
        $this->coupons     ??= new CouponModel();
        $this->redemptions ??= new CouponRedemptionModel();
    }

    /** The `coupons` feature flag of /app-config (default on). The admin switch for coupon use. */
    public function enabled(): bool
    {
        return (new AppConfigService())->flagOn('coupons');
    }

    /** Uppercase, no spaces; null when not a plausible code. */
    public static function normalize(string $raw): ?string
    {
        $c = strtoupper(preg_replace('/\s+/u', '', trim($raw)) ?? '');

        return preg_match('/\A[A-Z0-9_-]{3,32}\z/', $c) === 1 ? $c : null;
    }

    /** Rule check shared by quote, validate and redeem. $claimed: used_count already includes this use. */
    public function check(array $c, ?int $userId, int $subtotalSdg, ?int $nowTs = null, bool $claimed = false): ?CouponRejection
    {
        $now = $nowTs ?? time();
        if (!(int) $c['active']) {
            return CouponRejection::Inactive;
        }
        if ($c['starts_at'] !== null && strtotime((string) $c['starts_at'] . ' UTC') > $now) {
            return CouponRejection::NotStarted;
        }
        if ($c['ends_at'] !== null && strtotime((string) $c['ends_at'] . ' UTC') <= $now) {
            return CouponRejection::Expired;
        }
        if ($subtotalSdg < (int) $c['min_total']) {
            return CouponRejection::MinTotal;
        }
        if ($c['max_uses'] !== null && ((int) $c['used_count'] - ($claimed ? 1 : 0)) >= (int) $c['max_uses']) {
            return CouponRejection::Exhausted;
        }
        if ($userId !== null && $c['per_user_limit'] !== null
            && $this->redemptions->countForUser((int) $c['id'], $userId) >= (int) $c['per_user_limit']) {
            return CouponRejection::UserLimit;
        }

        return null;
    }

    /**
     * Non-throwing preview (cart quote). $userId null = anonymous: the per-user limit is only enforced at order time.
     *
     * @return array{valid:bool,code:string,type?:string,discount_sdg:int,message:?string,reason?:string}
     */
    public function preview(string $rawCode, ?int $userId, int $subtotalSdg, int $baseSdg): array
    {
        $code = self::normalize($rawCode);
        // Feature flag `coupons` off: every code looks unknown, nothing is discounted.
        $c = $code !== null && $this->enabled() ? $this->coupons->findByCode($code) : null;
        $bad = $c === null ? CouponRejection::NotFound : $this->check($c, $userId, $subtotalSdg);
        if ($bad !== null) {
            // R-11: unknown / inactive / expired / exhausted / used look identical (no oracle for code guessing).
            // The minimum total is only revealed to a signed-in customer, and only for a coupon that is otherwise usable.
            $reveal = $bad === CouponRejection::MinTotal && $userId !== null;
            $shown  = $reveal ? $bad : CouponRejection::NotFound;

            return ['valid' => false, 'code' => $code ?? trim($rawCode), 'discount_sdg' => 0, 'reason' => $shown->value, 'message' => $this->message($shown, $reveal ? $c : null)];
        }
        $d = $this->onGrid(CouponType::from((string) $c['type'])->discount((int) $c['value'], $baseSdg), $baseSdg);

        return ['valid' => true, 'code' => $code, 'type' => (string) $c['type'], 'discount_sdg' => $d, 'message' => null];
    }

    /**
     * Claims one use inside the caller's transaction and returns the coupon + discount.
     *
     * @return array{coupon_id:int,code:string,discount_sdg:int}
     * @throws ValidationFailedException
     */
    public function redeem(string $rawCode, int $userId, int $subtotalSdg, int $baseSdg): array
    {
        $code = self::normalize($rawCode);
        $c = $code !== null && $this->enabled() ? $this->coupons->findByCode($code) : null;
        if ($c === null) {
            $this->reject(CouponRejection::NotFound, null);
        }
        $now = gmdate('Y-m-d H:i:s');
        if (!$this->coupons->claimUse((int) $c['id'], $now)) {
            $fresh = $this->coupons->find((int) $c['id']);
            $this->reject(!$fresh || !(int) $fresh['active'] ? CouponRejection::Inactive : CouponRejection::Exhausted, $fresh);
        }
        $c = $this->coupons->find((int) $c['id']); // read under the row lock taken by the claim
        $bad = $this->check($c, $userId, $subtotalSdg, null, true);
        if ($bad !== null) {
            $this->reject($bad, $c); // the caller's rollback gives the claimed use back
        }
        $d = $this->onGrid(CouponType::from((string) $c['type'])->discount((int) $c['value'], $baseSdg), $baseSdg);
        if ($d <= 0) {
            $this->reject(CouponRejection::MinTotal, $c);
        }

        return ['coupon_id' => (int) $c['id'], 'code' => (string) $c['code'], 'discount_sdg' => $d];
    }

    public function recordRedemption(int $couponId, int $userId, int $orderId, int $amountSdg): void
    {
        $this->redemptions->insert([
            'coupon_id' => $couponId, 'user_id' => $userId, 'order_id' => $orderId,
            'amount_sdg' => $amountSdg, 'created_at' => gmdate('Y-m-d H:i:s'),
        ]);
    }

    /** Cancelled/expired order: the use goes back to the pool exactly once. */
    public function releaseForOrder(int $orderId): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $row = $this->redemptions->releaseForOrder($orderId, $now);
        if ($row !== null) {
            $this->coupons->releaseUse((int) $row['coupon_id'], $now);
        }
    }

    private function reject(CouponRejection $r, ?array $c): never
    {
        $reveal = $r === CouponRejection::MinTotal;
        throw new ValidationFailedException(['coupon_code' => $this->message($reveal ? $r : CouponRejection::NotFound, $reveal ? $c : null)]);
    }

    private function message(CouponRejection $r, ?array $c): string
    {
        if ($r === CouponRejection::MinTotal && $c !== null) {
            return lang($r->messageKey(), [number_format((int) $c['min_total'])]);
        }

        return lang('Store.coupon_invalid'); // one generic text for every other reason
    }

    // ---- admin ------------------------------------------------------------------------------------------------

    /** @return array{items:list<array<string,mixed>>,total:int} */
    public function listAdmin(int $page, int $perPage): array
    {
        $total = $this->coupons->countAllResults(false);
        $rows = $this->coupons->orderBy('id', 'DESC')->findAll($perPage, ($page - 1) * $perPage);

        return ['items' => array_map([$this, 'present'], $rows), 'total' => $total];
    }

    /** @return array<string,mixed> */
    public function get(int $id): array
    {
        $c = $this->coupons->find($id);
        if (!$c) {
            throw new NotFoundException(lang('Store.coupon_not_found'));
        }

        return $this->present($c);
    }

    /** @param array<string,mixed> $v validated by CouponAdminRequest */
    public function create(array $v, ?int $actorId): array
    {
        if ($this->coupons->findByCode($v['code'])) {
            throw new ConflictException(lang('Store.coupon_code_taken'));
        }
        $now = gmdate('Y-m-d H:i:s');
        try {
            $id = (int) $this->coupons->insert($this->toRow($v) + ['used_count' => 0, 'created_at' => $now, 'updated_at' => $now]);
        } catch (\Throwable $e) {
            if ($this->coupons->findByCode($v['code'])) {
                throw new ConflictException(lang('Store.coupon_code_taken'));
            }
            throw $e;
        }
        (new AuditLogService())->log($actorId, 'coupon_create', 'coupon', $id, ['coupon' => $v['code']]);

        return $this->get($id);
    }

    /** @param array<string,mixed> $v partial, validated */
    public function update(int $id, array $v, ?int $actorId): array
    {
        $cur = $this->coupons->find($id);
        if (!$cur) {
            throw new NotFoundException(lang('Store.coupon_not_found'));
        }
        if (isset($v['code']) && $v['code'] !== $cur['code']) {
            if ((int) $cur['used_count'] > 0) {
                throw new ValidationFailedException(['code' => lang('Store.coupon_code_locked')]);
            }
            $other = $this->coupons->findByCode($v['code']);
            if ($other && (int) $other['id'] !== $id) {
                throw new ConflictException(lang('Store.coupon_code_taken'));
            }
        }
        $row = $this->toRow($v);
        $merged = array_merge($cur, $row);
        if ($merged['type'] === CouponType::Percent->value && ((int) $merged['value'] < 1 || (int) $merged['value'] > 90)) {
            throw new ValidationFailedException(['value' => lang('Store.coupon_percent_range')]);
        }
        if ($merged['starts_at'] !== null && $merged['ends_at'] !== null && strtotime((string) $merged['ends_at']) <= strtotime((string) $merged['starts_at'])) {
            throw new ValidationFailedException(['ends_at' => lang('Store.coupon_window')]);
        }
        $row['updated_at'] = gmdate('Y-m-d H:i:s');
        $this->coupons->update($id, $row);
        (new AuditLogService())->log($actorId, 'coupon_update', 'coupon', $id, ['fields' => array_keys($row)]);

        return $this->get($id);
    }

    /** A coupon with redemptions is deactivated instead of deleted (history stays readable). */
    public function delete(int $id, ?int $actorId): void
    {
        $c = $this->coupons->find($id);
        if (!$c) {
            throw new NotFoundException(lang('Store.coupon_not_found'));
        }
        $used = $this->redemptions->where('coupon_id', $id)->countAllResults();
        if ($used > 0) {
            throw new ConflictException(lang('Store.coupon_has_history'));
        }
        $this->coupons->delete($id);
        (new AuditLogService())->log($actorId, 'coupon_delete', 'coupon', $id, ['coupon' => $c['code']]);
    }

    /** @param array<string,mixed> $v */
    private function toRow(array $v): array
    {
        $row = [];
        foreach (['code', 'type', 'value', 'min_total', 'max_uses', 'per_user_limit', 'starts_at', 'ends_at', 'active'] as $k) {
            if (array_key_exists($k, $v)) {
                $row[$k] = $v[$k] instanceof CouponType ? $v[$k]->value : $v[$k];
            }
        }

        return $row;
    }

    /** @param array<string,mixed> $c @return array<string,mixed> */
    private function present(array $c): array
    {
        return [
            'id' => (int) $c['id'], 'code' => $c['code'], 'type' => $c['type'], 'value' => (int) $c['value'],
            'min_total' => (int) $c['min_total'],
            'max_uses' => $c['max_uses'] !== null ? (int) $c['max_uses'] : null,
            'used_count' => (int) $c['used_count'],
            'per_user_limit' => $c['per_user_limit'] !== null ? (int) $c['per_user_limit'] : null,
            'starts_at' => $c['starts_at'] ? gmdate('Y-m-d\TH:i:s\Z', strtotime($c['starts_at'] . ' UTC')) : null,
            'ends_at' => $c['ends_at'] ? gmdate('Y-m-d\TH:i:s\Z', strtotime($c['ends_at'] . ' UTC')) : null,
            'active' => (bool) $c['active'],
        ];
    }

    /** Coupon discount on the price grid (nearest step) so the order total adds up; never takes the base to zero. */
    private function onGrid(int $discount, int $baseSdg): int
    {
        $step = (new PriceService())->step();
        $d    = PriceService::roundGrid($discount, $step);
        if ($d >= $baseSdg) {
            $d = max(0, $baseSdg - $step);
        }

        return $d;
    }
}
