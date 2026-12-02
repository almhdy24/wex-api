<?php

declare(strict_types=1);

namespace Tests\Unit;

use CodeIgniter\Test\CIUnitTestCase;

/** Duplicated shop-profile shaping was removed: GET /shop (PublicShopService) is the only producer. @internal */
final class SingleSourceTest extends CIUnitTestCase
{
    public function testSettingServiceNoLongerBuildsASecondShopProfile(): void
    {
        $this->assertFalse(method_exists(\App\Services\SettingService::class, 'getPublicSettings'), 'use PublicShopService::data()');
    }
}
