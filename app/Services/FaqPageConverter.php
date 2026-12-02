<?php

declare(strict_types=1);

namespace App\Services;

use App\Libraries\PageText;
use App\Models\FaqItemModel;
use App\Models\PageModel;
use App\Validation\Store\PageRequest;

/**
 * One-time, idempotent move of the old FAQ entries (table faq_items, never deleted here) into the stored 'faq' page.
 *  - The page is still the seeded default (seeded_hash = hash of the current seed text, never edited by an admin, text
 *    equal to the seed): the active entries, in their order, are appended under "## أسئلة المتجر" as
 *    "### question" + answer line + blank line. Each entry must pass the same validation as an admin save
 *    (banned phrases, returns guard, tokens, links); failing entries are skipped and listed.
 *  - The page was edited (or differs from the seed): it is left untouched; the entries are logged and listed in a report.
 * seeded_hash is kept and edited_at stays empty: the text is still "ours" (not an admin edit), and the seeder never
 * rewrites a page that has a seeded_hash anyway. The previous text is kept as a revision (restorable in the admin).
 * The marker heading makes a second run a no-op. Reports go to writable/ (JSON) only when something happened.
 */
class FaqPageConverter
{
    public const HEADING = '## أسئلة المتجر';
    public const REPORT  = 'pages-faq-migration.json';

    /** @return array<string,mixed> */
    public function run(): array
    {
        $db = \Config\Database::connect();
        if (!$db->tableExists('faq_items') || !$db->tableExists('pages')) {
            return ['status' => 'no_tables'];
        }
        $page = (new PageModel())->where('slug', 'faq')->first();
        if ($page === null) {
            return ['status' => 'no_page'];
        }
        $items = (new FaqItemModel())->where('is_active', 1)->orderBy('sort_order', 'ASC')->orderBy('id', 'ASC')->findAll();
        if ($items === []) {
            return ['status' => 'no_entries'];
        }
        if (str_contains((string) $page->body, self::HEADING)) {
            return ['status' => 'already'];
        }

        if (!$this->isSeededDefault($page)) {
            $list = array_map(static fn ($i): array => self::ref($i), $items);
            $res  = ['status' => 'page_edited', 'migrated' => [], 'skipped' => [], 'unmigrated' => $list];
            log_message('warning', 'FAQ migration: the faq page was edited by an admin, left untouched. Unmigrated entries: ' . json_encode($list, JSON_UNESCAPED_UNICODE));
            $this->report($res);

            return $res;
        }

        $blocks = [];
        $res    = ['status' => 'converted', 'migrated' => [], 'skipped' => [], 'unmigrated' => []];
        foreach ($items as $i) {
            $q = trim((string) preg_replace('/\s+/u', ' ', ltrim(PageText::sanitize((string) $i->question), "# \t")));
            $a = PageText::sanitize((string) $i->answer);
            $why = $q === '' || $a === '' ? 'empty question or answer' : $this->problem($q, $a);
            if ($why !== null) {
                $res['skipped'][] = self::ref($i) + ['reason' => $why];
                continue;
            }
            $blocks[]           = "### $q\n$a";
            $res['migrated'][] = (int) $i->id;
        }
        if ($blocks === []) {
            $res['status']     = 'nothing_valid';
            $res['unmigrated'] = $res['skipped'];
            $this->finish($res);

            return $res;
        }

        $body = rtrim((string) $page->body) . "\n\n" . self::HEADING . "\n\n" . implode("\n\n", $blocks);
        [$clean, $errors] = PageRequest::check(['body' => $body], $page->toArray());
        if ($errors !== []) {
            $res['status']     = 'invalid_page';
            $res['migrated']   = [];
            $res['unmigrated'] = array_map(static fn ($i): array => self::ref($i), $items);
            $res['errors']     = $errors;
            $this->finish($res);

            return $res;
        }

        $now = gmdate('Y-m-d H:i:s');
        $db->transStart();
        $db->table('page_revisions')->insert([
            'page_id' => $page->id, 'title' => (string) $page->title, 'body' => (string) $page->body,
            'title_en' => $page->title_en, 'body_en' => $page->body_en, 'effective_date' => $page->effective_date,
            'user_id' => null, 'created_at' => $now,
        ]);
        $db->table('pages')->where('id', $page->id)->update(['body' => $clean['body'], 'updated_at' => $now]);
        $db->transComplete();
        $res['unmigrated'] = $res['skipped'];
        $this->finish($res);

        return $res;
    }

    private function isSeededDefault(object $page): bool
    {
        if (empty($page->seeded_hash) || !empty($page->edited_at)) {
            return false;
        }
        $data = json_decode((string) file_get_contents(__DIR__ . '/../Libraries/data/policy_pages.json'), true);
        $seed = is_array($data) ? ($data['faq'] ?? null) : null;
        if (!is_array($seed)) {
            return false;
        }

        return hash_equals($page->seeded_hash, hash('sha256', json_encode($seed, JSON_UNESCAPED_UNICODE)))
            && (string) $page->body === (string) $seed['body']['ar']
            && (string) $page->title === (string) $seed['title']['ar'];
    }

    /** First problem found with one entry, or null. The heading line is not screened by the banned-phrase check, so the question is checked as plain text. */
    private function problem(string $q, string $a): ?string
    {
        foreach ([$q, $a, "### $q\n$a"] as $text) {
            [, $errors] = PageRequest::check(['body' => $text], ['slug' => 'faq']);
            if ($errors !== []) {
                return implode(' ', $errors);
            }
        }

        return null;
    }

    /** @return array{id:int,question:string} */
    private static function ref(object $i): array
    {
        return ['id' => (int) $i->id, 'question' => mb_substr((string) $i->question, 0, 40)];
    }

    private function finish(array $res): void
    {
        log_message('notice', 'FAQ migration: ' . json_encode(['status' => $res['status'], 'migrated' => $res['migrated'], 'skipped' => $res['skipped']], JSON_UNESCAPED_UNICODE));
        $this->report($res);
    }

    private function report(array $res): void
    {
        @file_put_contents(WRITEPATH . self::REPORT, json_encode(['at' => gmdate('c')] + $res, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    }
}
