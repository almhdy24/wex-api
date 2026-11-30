<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Exceptions\ConflictException;
use App\Services\OrderStateMachine;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Wex;

/**
 * The ONE transition table (mirrors docs/LOGIC-AUDIT.md section 1). Every (from, to) pair of the 8 statuses
 * is checked, so adding or removing a transition in OrderStateMachine without updating the table fails here.
 *
 * @internal
 */
final class OrderStateMachineTest extends CIUnitTestCase
{
    private const P = Wex::ORDER_STATUS_PENDING_PAYMENT;
    private const R = Wex::ORDER_STATUS_PAYMENT_REVIEW;
    private const C = Wex::ORDER_STATUS_CONFIRMED;
    private const U = Wex::ORDER_STATUS_READY_FOR_PICKUP;
    private const D = Wex::ORDER_STATUS_OUT_FOR_DELIVERY;
    private const F = Wex::ORDER_STATUS_COMPLETED;
    private const X = Wex::ORDER_STATUS_CANCELLED;
    private const E = Wex::ORDER_STATUS_EXPIRED;

    /** @return array<string, list<string>> */
    private static function table(): array
    {
        return [
            self::P => [self::R, self::X, self::E],
            self::R => [self::C, self::P, self::E, self::X],
            self::C => [self::U, self::D, self::F, self::X],
            self::U => [self::F, self::X],
            self::D => [self::F, self::X],
            self::F => [],
            self::X => [],
            self::E => [],
        ];
    }

    /** @return iterable<string, array{string,string,bool}> */
    public static function pairs(): iterable
    {
        $table = self::table();
        foreach (Wex::ORDER_STATUSES as $from) {
            foreach (Wex::ORDER_STATUSES as $to) {
                yield "$from -> $to" => [$from, $to, in_array($to, $table[$from], true)];
            }
        }
    }

    /** @dataProvider pairs */
    public function testEveryPair(string $from, string $to, bool $legal): void
    {
        $this->assertSame($legal, OrderStateMachine::canTransition($from, $to));
        if ($legal) {
            OrderStateMachine::assertCanTransition($from, $to);
            $this->addToAssertionCount(1);
        } else {
            $this->expectException(ConflictException::class);
            OrderStateMachine::assertCanTransition($from, $to);
        }
    }

    public function testTableCoversAllStatuses(): void
    {
        $this->assertEqualsCanonicalizing(Wex::ORDER_STATUSES, array_keys(self::table()));
    }

    public function testTerminalStatesHaveNoExit(): void
    {
        foreach ([self::F, self::X, self::E] as $t) {
            foreach (Wex::ORDER_STATUSES as $to) {
                $this->assertFalse(OrderStateMachine::canTransition($t, $to), "$t -> $to");
            }
        }
    }

    public function testUnknownStatusIsIllegal(): void
    {
        $this->assertFalse(OrderStateMachine::canTransition('bogus', self::C));
        $this->assertFalse(OrderStateMachine::canTransition(self::P, 'bogus'));
    }

    /** Stock is released exactly when a non-terminal order is cancelled or expires. */
    public function testStockRestoreMatrix(): void
    {
        foreach (Wex::ORDER_STATUSES as $from) {
            foreach (Wex::ORDER_STATUSES as $to) {
                $expected = in_array($to, [self::X, self::E], true) && in_array($from, [self::P, self::R, self::C, self::U, self::D], true);
                $this->assertSame($expected, OrderStateMachine::shouldRestoreStock($from, $to), "$from -> $to");
            }
        }
    }

    public function testFulfilmentMustMatchDeliveryType(): void
    {
        OrderStateMachine::assertMatchesDeliveryType(Wex::DELIVERY_TYPE_PICKUP, self::U);
        OrderStateMachine::assertMatchesDeliveryType(Wex::DELIVERY_TYPE_DELIVERY, self::D);
        $this->expectException(ConflictException::class);
        OrderStateMachine::assertMatchesDeliveryType(Wex::DELIVERY_TYPE_PICKUP, self::D);
    }
}
