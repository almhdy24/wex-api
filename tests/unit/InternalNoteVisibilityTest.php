<?php

namespace Tests\Unit;

use App\Presenters\CustomerOrderPresenter;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * @internal
 */
final class InternalNoteVisibilityTest extends CIUnitTestCase
{
    public function testCustomerTimelineHidesInternalNotes(): void
    {
        $order = [
            'id' => 1, 'order_number' => 'WEX-1', 'status' => 'confirmed',
            'timeline' => [
                ['id' => 1, 'to_status' => 'confirmed', 'event_type' => 'status_changed', 'note' => ''],
                ['id' => 2, 'to_status' => 'confirmed', 'event_type' => 'internal_note', 'note' => 'العميل طلب التأجيل'],
            ],
        ];
        $out = CustomerOrderPresenter::present($order);
        $types = array_column($out['timeline'], 'event_type');
        $this->assertSame(['status_changed'], $types);
        $this->assertStringNotContainsString('التأجيل', json_encode($out, JSON_UNESCAPED_UNICODE));
    }
}
