<?php

declare(strict_types=1);

namespace Tests\Unit;

use CodeIgniter\Test\CIUnitTestCase;
use Config\PushTemplates;

/**
 * One source for notification types: PushTemplates::CATEGORY_MAP. The notification-centre filters (orders/promos)
 * are derived from it, so a new customer type can never be missing from a filter.
 *
 * @internal
 */
final class NotificationGroupsTest extends CIUnitTestCase
{
    public function testEveryCustomerTypeBelongsToExactlyOneCentreGroup(): void
    {
        $groups = PushTemplates::centreGroups();
        foreach (array_keys(PushTemplates::CATEGORY_MAP) as $type) {
            if (PushTemplates::isAdminOnly($type) || $type === 'test') {
                continue;
            }
            $in = array_keys(array_filter($groups, static fn (array $types): bool => in_array($type, $types, true)));
            $this->assertCount(1, $in, "{$type} must be in exactly one centre group, found: " . implode(',', $in));
        }
        foreach ($groups as $g => $types) {
            foreach ($types as $t) {
                $this->assertArrayHasKey($t, PushTemplates::CATEGORY_MAP, "{$g} lists unknown type {$t}");
            }
        }
    }

    public function testAdminOnlyAndTestTypesAreNeverInACentreGroup(): void
    {
        $all = array_merge(...array_values(PushTemplates::centreGroups()));
        foreach ($all as $t) {
            $this->assertFalse(PushTemplates::isAdminOnly($t));
            $this->assertNotSame('test', $t);
        }
    }
}
