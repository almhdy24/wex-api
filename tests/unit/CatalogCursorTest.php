<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Libraries\CatalogCursor;
use CodeIgniter\Test\CIUnitTestCase;

/** @internal */
final class CatalogCursorTest extends CIUnitTestCase
{
    public function testRoundTripBindsSortAndFilters(): void
    {
        $f = ['category' => 'laptops', 'spec' => ['ram_gb' => ['values' => ['16']]]];
        $c = CatalogCursor::encode(42, 'price_asc', $f);
        $this->assertSame(['id' => 42, 'sort' => 'price_asc'], CatalogCursor::decode($c, 'price_asc', $f));
        $this->assertNull(CatalogCursor::decode($c, 'newest', $f));
        $this->assertNull(CatalogCursor::decode($c, 'price_asc', ['category' => 'phones']));
        $this->assertNull(CatalogCursor::decode($c . 'a', 'price_asc', $f));
        $this->assertNull(CatalogCursor::decode('x', 'price_asc', $f));
    }

    public function testCursorExpires(): void
    {
        $c = CatalogCursor::encode(7, 'newest', [], 1000);
        $this->assertNotNull(CatalogCursor::decode($c, 'newest', [], 1000 + CatalogCursor::TTL));
        $this->assertNull(CatalogCursor::decode($c, 'newest', [], 1001 + CatalogCursor::TTL));
    }

    public function testFilterOrderDoesNotMatter(): void
    {
        $this->assertSame(CatalogCursor::filterHash(['a' => 1, 'b' => 2]), CatalogCursor::filterHash(['b' => 2, 'a' => 1]));
    }
}
