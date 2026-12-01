<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Seeds\DatabaseSeeder;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\Libraries\LeakScanner;

/** Round C.1 B: GET /products/compare is a public, forgiving read that never exposes the reference price or rate. @internal */
final class CompareEndpointTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $seed        = DatabaseSeeder::class;

    protected function setUp(): void
    {
        parent::setUp();
        $db = \Config\Database::connect();
        $db->table('products')->whereIn('id', [1, 2, 9])->update(['is_active' => 1, 'is_draft' => 0, 'stock_quantity' => 20, 'compare_at_price' => 1500]);
    }

    private function compare(string $query, array $headers = []): array
    {
        $r = $this->withHeaders($headers)->get('/api/v1/products/compare' . $query);

        return [$r->response()->getStatusCode(), json_decode((string) $r->getJSON(), true) ?? []];
    }

    public function testMissingOrEmptyIdsIs422WithTheSingleErrorFormat(): void
    {
        foreach (['', '?ids=', '?ids=,,'] as $q) {
            [$status, $body] = $this->compare($q);
            $this->assertSame(422, $status, $q);
            $this->assertArrayHasKey('ids', $body['error']['fields'] ?? [], $q);
            $this->assertArrayHasKey('request_id', $body['error']);
        }
    }

    public function testInvalidIdsAre422(): void
    {
        foreach (['?ids=1,x', '?ids=1,0', '?ids=1,-2', '?ids=1.5,2', '?ids=1,2;3', '?ids=abc', '?ids=1,%20,%00'] as $q) {
            $this->assertSame(422, $this->compare($q)[0], $q);
        }
    }

    public function testFewerThanTwoOrMoreThanThreeDistinctIdsIs422(): void
    {
        $this->assertSame(422, $this->compare('?ids=1')[0]);
        $this->assertSame(422, $this->compare('?ids=1,1,1')[0], 'duplicates collapse to one');
        $this->assertSame(422, $this->compare('?ids=1,2,9,4')[0]);
        $this->assertSame(422, $this->compare('?ids=1,2,9,10,11,12')[0]);
        $this->assertSame(200, $this->compare('?ids=1,2,9')[0]);
        $this->assertSame(200, $this->compare('?ids[]=1&ids[]=2')[0], 'array form');
    }

    public function testGuestNeedsNoAuthAndABadTokenDoesNotMatter(): void
    {
        [$status, $body] = $this->compare('?ids=1,2');
        $this->assertSame(200, $status);
        $this->assertCount(2, $body['data']['products']);
        $this->assertSame(200, $this->compare('?ids=1,2', ['Authorization' => 'Bearer junk'])[0]);
    }

    public function testDeletedInactiveAndDraftIdsAreDroppedSilently(): void
    {
        $db = \Config\Database::connect();

        [$status, $body] = $this->compare('?ids=1,999999,2');
        $this->assertSame(200, $status);
        $this->assertSame([1, 2], array_column($body['data']['products'], 'id'), 'request order kept, unknown id dropped');
        foreach ($body['data']['rows'] as $row) {
            $this->assertCount(2, $row['values'], 'cells follow the products that remain');
        }

        $db->table('products')->where('id', 2)->update(['is_active' => 0]);
        [$status, $body] = $this->compare('?ids=1,2,9');
        $this->assertSame(200, $status);
        $this->assertSame([1, 9], array_column($body['data']['products'], 'id'), 'inactive product dropped');

        $db->table('products')->where('id', 9)->update(['is_active' => 0, 'is_draft' => 1]);
        [$status, $body] = $this->compare('?ids=1,2,9');
        $this->assertSame(200, $status);
        $this->assertSame([1], array_column($body['data']['products'], 'id'), 'draft product dropped');

        [$status, $body] = $this->compare('?ids=888888,999999');
        $this->assertSame(200, $status);
        $this->assertSame([], $body['data']['products']);
        $this->assertSame([], $body['data']['rows']);
    }

    public function testResponseNeverExposesReferencePriceOrRate(): void
    {
        foreach (['?ids=1,2', '?ids=1,2,9', '?ids=1,999999,2'] as $q) {
            foreach ([[], ['Authorization' => 'Bearer junk']] as $h) {
                [, $body] = $this->compare($q, $h);
                $this->assertSame([], LeakScanner::find($body), "compare{$q} leaks a reference price / rate key");
                $json = (string) json_encode($body, JSON_UNESCAPED_UNICODE);
                $this->assertStringNotContainsString('درهم', $json);
                $this->assertDoesNotMatchRegularExpression('/\bAED\b/i', $json);
            }
        }
    }
}
