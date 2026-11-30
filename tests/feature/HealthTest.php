<?php

declare(strict_types=1);

namespace Tests\Feature;

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;

/** @internal */
final class HealthTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $namespace = 'App';
    protected $refresh   = false;

    public function testHealthIsMinimalAndUncached(): void
    {
        $r = $this->get('/api/v1/health');
        $r->assertStatus(200);
        $this->assertSame(['status' => 'ok'], json_decode($r->getJSON(), true));
        $this->assertStringContainsString('no-store', $r->response()->getHeaderLine('Cache-Control'));
        $this->assertStringNotContainsStringIgnoringCase(ENVIRONMENT, (string) $r->getJSON());
    }
}
