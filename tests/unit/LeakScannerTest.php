<?php

declare(strict_types=1);

namespace Tests\Unit;

use CodeIgniter\Test\CIUnitTestCase;
use Tests\Support\Libraries\LeakScanner;

/** The leak detector itself: it must flag an injected reference-price key at any depth and pass clean payloads. @internal */
final class LeakScannerTest extends CIUnitTestCase
{
    public function testCleanPayloadPasses(): void
    {
        $clean = ['data' => [['id' => 1, 'price_sdg' => 3715000, 'compare_at_sdg' => null, 'rating' => 4, 'items' => [['unit_price_sdg' => 5000]]]]];
        $this->assertSame([], LeakScanner::find($clean));
    }

    public function testInjectedKeysAreFoundAtAnyDepth(): void
    {
        foreach (['price_aed', 'base_price', 'rate', 'exchange_rate', 'rate_sdg_snapshot', 'unit_price_aed', 'price_AED', 'fx-rate', 'compare_at_price'] as $key) {
            $payload = ['data' => ['items' => [['id' => 1, 'nested' => [$key => 650]]]]];
            $this->assertNotSame([], LeakScanner::find($payload), $key);
            $this->assertStringEndsWith($key, LeakScanner::find($payload)[0]);
        }
    }
}
