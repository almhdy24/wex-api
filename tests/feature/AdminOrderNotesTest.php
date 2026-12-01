<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Seeds\DatabaseSeeder;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\Concerns\ReviewFixtures;
use Tests\Support\Concerns\StoreFixtures;

/**
 * Round C.2: staff-only order notes (GET detail `notes`, POST /admin/orders/{no}/notes).
 *
 * @internal
 */
final class AdminOrderNotesTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use StoreFixtures;
    use ReviewFixtures;

    protected $namespace   = 'App';
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $seed        = DatabaseSeeder::class;

    private string $admin = '';
    private string $staff = '';
    private string $cust  = '';
    private int $custId   = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin  = $this->tokenFor($this->staffUser('note-admin@wex.sd', 'admin', 'سلمى المديرة'));
        $this->staff  = $this->tokenFor($this->staffUser('note-staff@wex.sd', 'staff', 'عمر الموظف'));
        $c            = $this->makeUser('note-cust@example.com');
        $this->custId = (int) $c->id;
        $this->cust   = $this->tokenFor($c);
    }

    private function post(array $o, array $body, ?string $tok = null)
    {
        return $this->api('POST', "/api/v1/admin/orders/{$o['no']}/notes", $tok ?? $this->admin, $body);
    }

    private function noteCount(int $orderId): int
    {
        return $this->eventCount($orderId, 'internal_note');
    }

    public function testDetailListsNotesNewestFirstWithAuthorAndTime(): void
    {
        $o = $this->reviewOrder($this->custId);
        $this->post($o, ['note' => 'الأولى'], $this->staff)->assertStatus(201);
        $this->post($o, ['note' => 'الثانية'], $this->admin)->assertStatus(201);

        $r = $this->api('GET', "/api/v1/admin/orders/{$o['no']}", $this->admin);
        $r->assertStatus(200);
        $notes = $this->json($r)['data']['notes'];
        $this->assertCount(2, $notes);
        $this->assertSame(['الثانية', 'الأولى'], array_column($notes, 'text'));
        $this->assertSame(['سلمى المديرة', 'عمر الموظف'], array_column($notes, 'author_name'));
        foreach ($notes as $n) {
            $this->assertSame(['author_name', 'created_at', 'id', 'text'], $this->sortedKeys($n));
            $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $n['created_at']);
        }
    }

    /** @param array<string,mixed> $a @return list<string> */
    private function sortedKeys(array $a): array
    {
        $k = array_keys($a);
        sort($k);

        return $k;
    }

    public function testDetailWithoutNotesHasAnEmptyList(): void
    {
        $o = $this->reviewOrder($this->custId);
        $this->assertSame([], $this->json($this->api('GET', "/api/v1/admin/orders/{$o['no']}", $this->admin))['data']['notes']);
    }

    public function testPostAppendsANoteAddedEventAndReturnsTheDetail(): void
    {
        $o = $this->reviewOrder($this->custId);
        $before = $this->eventCount($o['id']);

        $r = $this->post($o, ['note' => "  اتصلت بالعميل\nوأكد   الموعد  "]);
        $r->assertStatus(201);
        $d = $this->json($r)['data'];
        $this->assertSame($before + 1, $this->eventCount($o['id']));
        $this->assertSame("اتصلت بالعميل\nوأكد الموعد", $d['notes'][0]['text'], 'trimmed, runs of spaces collapsed, line breaks kept');
        $this->assertSame('سلمى المديرة', $d['notes'][0]['author_name']);
        $last = end($d['timeline']);
        $this->assertSame('note_added', $last['type']);
        $this->assertSame('internal_note', $last['event_type']);
        $this->assertSame('staff', $last['actor_type']);
        $this->assertSame('سلمى المديرة', $last['actor_name']);
        $this->assertSame('payment_review', $d['status'], 'a note never moves the order');
    }

    public function testEmptyOrBlankOrNonStringNoteIs422AndStoresNothing(): void
    {
        $o = $this->reviewOrder($this->custId);
        foreach ([[], ['note' => ''], ['note' => "   \n\t "], ['note' => ['x']], ['note' => null], ['note' => '<b></b>']] as $body) {
            $r = $this->post($o, $body);
            $r->assertStatus(422);
            $j = $this->json($r);
            $this->assertSame('VALIDATION_FAILED', $j['error']['code']);
            $this->assertArrayHasKey('note', $j['error']['fields']);
            $this->assertArrayHasKey('request_id', $j['error']);
        }
        $this->assertSame(0, $this->noteCount($o['id']));
    }

    public function testNoteLimitIs1000Characters(): void
    {
        $o = $this->reviewOrder($this->custId);
        $this->post($o, ['note' => str_repeat('ا', 1001)])->assertStatus(422);
        $this->assertSame(0, $this->noteCount($o['id']));
        $this->post($o, ['note' => str_repeat('ا', 1000)])->assertStatus(201);
        $this->assertSame(1, $this->noteCount($o['id']));
        $notes = $this->json($this->api('GET', "/api/v1/admin/orders/{$o['no']}", $this->admin))['data']['notes'];
        $this->assertSame(1000, mb_strlen($notes[0]['text']));
    }

    public function testMarkupIsStrippedFromTheStoredNote(): void
    {
        $o = $this->reviewOrder($this->custId);
        $this->post($o, ['note' => '<script>alert(1)</script>تم التحقق'])->assertStatus(201);
        $notes = $this->json($this->api('GET', "/api/v1/admin/orders/{$o['no']}", $this->admin))['data']['notes'];
        $this->assertStringNotContainsString('<', $notes[0]['text']);
        $this->assertStringContainsString('تم التحقق', $notes[0]['text']);
    }

    public function testCustomersNeverSeeOrPostNotes(): void
    {
        $o = $this->reviewOrder($this->custId);
        $this->post($o, ['note' => 'سر داخلي للموظفين'])->assertStatus(201);
        $this->assertCount(1, $this->json($this->api('GET', "/api/v1/admin/orders/{$o['no']}", $this->admin))['data']['notes'], 'staff see it');

        $this->post($o, ['note' => 'x'], $this->cust)->assertStatus(403);

        $r = $this->api('GET', "/api/v1/orders/{$o['no']}", $this->cust);
        $r->assertStatus(200);
        $this->assertStringNotContainsString('سر داخلي', (string) $r->getJSON());
        $this->assertArrayNotHasKey('notes', $this->json($r)['data']);
        $this->assertSame(1, $this->noteCount($o['id']));
    }
}
