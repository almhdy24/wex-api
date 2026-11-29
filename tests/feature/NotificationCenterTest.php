<?php

namespace Tests\Feature;

use App\Database\Seeds\DatabaseSeeder;
use App\Models\UserModel;
use App\Services\NotificationService;
use App\Services\TokenService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;

/** @internal */
final class NotificationCenterTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $seed        = DatabaseSeeder::class;

    private function user(): array
    {
        $u = (new UserModel())->where('role', 'customer')->first() ?? (new UserModel())->first();
        $token = (new TokenService())->generateAccessToken($u)['access_token'];

        return [$u, ['Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json']];
    }

    public function testCursorGroupDeleteAndPrefs(): void
    {
        [$u, $h] = $this->user();
        $svc = new NotificationService();
        $ids = [];
        foreach ([['order_created', 'طلب'], ['announcement', 'عرض'], ['order_confirmed', 'تأكيد'], ['price_lock_expiring', 'مهلة']] as [$type, $title]) {
            $ids[] = $svc->notify((int) $u->id, $type, $title, 'نص', null, null, [], ['skip_push' => true])->id;
        }

        // Cursor pagination
        $first = json_decode($this->withHeaders($h)->get('/api/v1/notifications?per_page=2')->getJSON(), true);
        $this->assertCount(2, $first['data']);
        $next = $first['meta']['next_cursor'] ?? null;
        $page2 = json_decode($this->withHeaders($h)->get('/api/v1/notifications?per_page=2&cursor=' . $first['data'][1]['id'])->getJSON(), true);
        $this->assertNotEmpty($page2['data']);
        $this->assertLessThan($first['data'][1]['id'], $page2['data'][0]['id']);

        // Group filter
        $promos = json_decode($this->withHeaders($h)->get('/api/v1/notifications?type=promos&per_page=50')->getJSON(), true)['data'];
        $this->assertNotEmpty($promos);
        foreach ($promos as $n) {
            $this->assertContains($n['type'], ['announcement', 'price_alert']);
        }
        $this->assertArrayHasKey('deep_link', $promos[0]);

        // Read + read-all + delete
        $id = (int) $ids[0];
        $this->withHeaders($h)->withBody('{}')->post("/api/v1/notifications/{$id}/read")->assertStatus(200);
        $this->withHeaders($h)->withBody('{}')->post('/api/v1/notifications/read-all')->assertStatus(200);
        $count = json_decode($this->withHeaders($h)->get('/api/v1/notifications/unread-count')->getJSON(), true)['data']['unread_count'];
        $this->assertSame(0, $count);
        $this->withHeaders($h)->delete("/api/v1/notifications/{$id}")->assertStatus(200);
        $this->withHeaders($h)->delete("/api/v1/notifications/{$id}")->assertStatus(404);

        // Prefs round trip
        $put = $this->withHeaders($h)->withBody(json_encode(['order_updates' => false, 'price_lock' => false, 'promos' => true]))->put('/api/v1/notifications/prefs');
        $put->assertStatus(200);
        $p = json_decode($this->withHeaders($h)->get('/api/v1/notifications/prefs')->getJSON(), true)['data'];
        $this->assertFalse($p['order_updates']);
        $this->assertFalse($p['price_lock']);
        $this->assertTrue($p['promos']);
    }
}
