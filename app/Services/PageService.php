<?php

declare(strict_types=1);

namespace App\Services;

use App\Entities\Page;
use App\Exceptions\NotFoundException;
use App\Exceptions\ValidationFailedException;
use App\Libraries\PageText;
use App\Models\PageModel;
use App\Models\PageRevisionModel;
use App\Validation\Store\PageRequest;

/**
 * Store pages (privacy, terms, returns, delivery, contact, faq, delete-account, about, and any other slug) edited in the admin.
 * The text is plain (docs/PAGES-FORMAT.md). Every content change keeps the previous version in page_revisions (last 10).
 */
class PageService
{
    /** Content columns copied into a revision and back. */
    private const CONTENT = ['title', 'body', 'title_en', 'body_en', 'effective_date'];

    protected PageModel $pages;
    protected PageRevisionModel $revisions;
    protected AuditLogService $auditLogs;

    public function __construct(?PageModel $pages = null, ?PageRevisionModel $revisions = null, ?AuditLogService $auditLogs = null)
    {
        $this->pages     = $pages ?? new PageModel();
        $this->revisions = $revisions ?? new PageRevisionModel();
        $this->auditLogs = $auditLogs ?? new AuditLogService();
    }

    // ---------- public ----------

    /** Active slugs with a non-empty body: which pages the admin has published (no body). */
    public function overrides(): array
    {
        $rows = $this->pages->select('slug, title, updated_at')->where('is_active', 1)->where('body !=', '')->orderBy('id', 'ASC')->findAll();

        return array_map(fn (Page $p): array => ['slug' => $p->slug, 'title' => $p->title, 'updated_at' => self::iso($p->updated_at)], $rows);
    }

    /** Public list item (GET /pages): dates as ISO-8601 strings, never a serialised PHP date object. */
    public function listShape(Page $p): array
    {
        return ['id' => (int) $p->id, 'slug' => (string) $p->slug, 'title' => (string) $p->title, 'updated_at' => self::iso($p->updated_at)];
    }

    public function getActivePages(): array
    {
        return $this->pages->select('id, slug, title, updated_at')->where('is_active', 1)->orderBy('id', 'ASC')->findAll();
    }

    public function getAllPages(): array
    {
        return $this->pages->orderBy('id', 'ASC')->findAll();
    }

    public function getPageBySlug(string $slug): Page
    {
        $page = $this->pages->where('slug', $slug)->where('is_active', 1)->where('body !=', '')->first();
        if (!$page) {
            throw new NotFoundException('الصفحة المطلوبة غير موجودة.');
        }

        return $page;
    }

    /**
     * Public shape: {slug,title,body,effective_date,updated_at,etag,lang}. Tokens are resolved (except the form block token).
     * lang=en serves the English text where the admin wrote it, Arabic otherwise (lang says which one was served).
     *
     * @return array<string,mixed>
     */
    public function publicShape(Page $p, string $lang = 'ar'): array
    {
        $useEn = $lang === 'en' && trim((string) $p->body_en) !== '';
        $served = $useEn ? 'en' : 'ar';
        $title  = PageText::render($useEn && trim((string) $p->title_en) !== '' ? (string) $p->title_en : (string) $p->title, $served);
        $body   = PageText::render($useEn ? (string) $p->body_en : (string) $p->body, $served);
        $date   = $p->effective_date ? (string) $p->effective_date : null;
        $upd    = self::iso($p->updated_at);

        return [
            'slug'           => $p->slug,
            'title'          => $title,
            'body'           => $body,
            'effective_date' => $date,
            'updated_at'     => $upd,
            'etag'           => substr(hash('sha256', implode("\x1f", [$p->slug, $served, $title, $body, (string) $date, (string) $upd])), 0, 24),
            'lang'           => $served,
        ];
    }

    // ---------- admin ----------

    public function getPageById(int $id): Page
    {
        $page = $this->pages->find($id);
        if (!$page) {
            throw new NotFoundException('الصفحة المطلوبة غير موجودة.');
        }

        return $page;
    }

    public function createPage(array $data, int $userId, ?string $ip = null): Page
    {
        [$clean, $errors] = PageRequest::check($data, null);
        if (!isset($errors['slug']) && isset($clean['slug']) && $this->pages->where('slug', $clean['slug'])->countAllResults() > 0) {
            $errors['slug'] = lang('Pages.slug_taken');
        }
        if ($errors !== []) {
            throw new ValidationFailedException('يرجى التحقق من حقول الصفحة.', $errors);
        }
        $clean['is_active'] ??= 1;
        $clean['edited_at'] = gmdate('Y-m-d H:i:s');

        $id    = (int) $this->pages->insert($clean);
        $saved = $this->getPageById($id);
        $this->auditLogs->log($userId, 'page_created', 'page', $id, ['new' => self::audit($saved)], $ip);

        return $saved;
    }

    public function updatePage(int $id, array $data, int $userId, ?string $ip = null): Page
    {
        $db = \Config\Database::connect();
        $db->transStart();
        $existing = $this->lock($id);
        [$clean, $errors] = PageRequest::check($data, $existing->toArray());
        if (isset($clean['slug']) && $clean['slug'] !== $existing->slug
            && $this->pages->where('slug', $clean['slug'])->where('id !=', $id)->countAllResults() > 0) {
            $errors['slug'] = lang('Pages.slug_taken');
        }
        if ($errors !== []) {
            $db->transComplete();
            throw new ValidationFailedException('يرجى التحقق من حقول الصفحة.', $errors);
        }

        $changed = false;
        foreach (self::CONTENT as $f) {
            if (array_key_exists($f, $clean) && (string) $clean[$f] !== (string) ($existing->{$f} ?? '')) {
                $changed = true;
            }
        }
        if ($changed) {
            $this->snapshot($existing, $userId);
            $clean['edited_at'] = gmdate('Y-m-d H:i:s');
        }
        if ($clean !== []) {
            $this->pages->update($id, $clean);
        }
        $updated = $this->getPageById($id);
        $db->transComplete();

        $this->auditLogs->log($userId, 'page_updated', 'page', $id, ['old' => self::audit($existing), 'new' => self::audit($updated)], $ip);

        return $updated;
    }

    public function deletePage(int $id, int $userId, ?string $ip = null): void
    {
        $existing = $this->getPageById($id);
        if (PageRequest::isProtected($existing->slug)) {
            throw new ValidationFailedException(lang('Pages.protected_delete'), ['page' => lang('Pages.protected_delete')]);
        }
        $db = \Config\Database::connect();
        $db->transStart();
        $this->revisions->where('page_id', $id)->delete();
        $this->pages->delete($id);
        $db->transComplete();
        $this->auditLogs->log($userId, 'page_deleted', 'page', $id, ['old' => self::audit($existing)], $ip);
    }

    public function togglePage(int $id, int $userId, ?string $ip = null): Page
    {
        $existing  = $this->getPageById($id);
        $newActive = $existing->is_active ? 0 : 1;
        if ($newActive === 0 && PageRequest::isProtected($existing->slug)) {
            throw new ValidationFailedException(lang('Pages.protected_inactive'), ['page' => lang('Pages.protected_inactive')]);
        }
        $this->pages->update($id, ['is_active' => $newActive]);
        $updated = $this->getPageById($id);
        $this->auditLogs->log($userId, 'page_toggled', 'page', $id, ['is_active' => $newActive], $ip);

        return $updated;
    }

    /** @return list<array<string,mixed>> newest first, at most 10 */
    public function revisions(int $id): array
    {
        $this->getPageById($id);

        return $this->revisions->forPage($id);
    }

    public function restore(int $id, int $revisionId, int $userId, ?string $ip = null): Page
    {
        $db = \Config\Database::connect();
        $db->transStart();
        $existing = $this->lock($id);
        $rev      = $this->revisions->where('page_id', $id)->find($revisionId);
        if (!$rev) {
            $db->transComplete();
            throw new NotFoundException(lang('Pages.revision_gone'));
        }
        $data = array_intersect_key($rev, array_flip(self::CONTENT));
        [$clean, $errors] = PageRequest::check($data, $existing->toArray());
        if ($errors !== []) {
            $db->transComplete();
            throw new ValidationFailedException('يرجى التحقق من حقول الصفحة.', $errors);
        }
        $this->snapshot($existing, $userId); // the version being replaced stays restorable too
        $clean['edited_at'] = gmdate('Y-m-d H:i:s');
        $this->pages->update($id, $clean);
        $updated = $this->getPageById($id);
        $db->transComplete();

        $this->auditLogs->log($userId, 'page_restored', 'page', $id, ['revision_id' => $revisionId, 'new' => self::audit($updated)], $ip);

        return $updated;
    }

    // ---------- internals ----------

    /** Loads the page; on MySQL the row is locked until the transaction ends (two admins saving at once do not lose a revision). */
    private function lock(int $id): Page
    {
        $db = \Config\Database::connect();
        if ($db->DBDriver === 'MySQLi') {
            $db->query('SELECT id FROM pages WHERE id = ? FOR UPDATE', [$id]);
        }

        return $this->getPageById($id);
    }

    private function snapshot(Page $p, int $userId): void
    {
        $this->revisions->insert([
            'page_id'        => $p->id,
            'title'          => (string) $p->title,
            'body'           => (string) $p->body,
            'title_en'       => $p->title_en,
            'body_en'        => $p->body_en,
            'effective_date' => $p->effective_date,
            'user_id'        => $userId > 0 ? $userId : null,
            'created_at'     => gmdate('Y-m-d H:i:s'),
        ]);
        $this->revisions->prune((int) $p->id);
    }

    /** Audit detail without the page text (it can be 60000 characters): lengths and a digest identify the version. */
    private static function audit(Page $p): array
    {
        return [
            'slug'           => $p->slug,
            'title'          => $p->title,
            'is_active'      => (bool) $p->is_active,
            'effective_date' => $p->effective_date,
            'body_length'    => mb_strlen((string) $p->body),
            'body_en_length' => mb_strlen((string) $p->body_en),
            'body_sha'       => substr(sha1((string) $p->body . "\x1f" . (string) $p->body_en), 0, 16),
        ];
    }

    private static function iso(mixed $t): ?string
    {
        if ($t === null || $t === '') {
            return null;
        }
        $ts = is_object($t) && method_exists($t, 'getTimestamp') ? $t->getTimestamp() : strtotime((string) $t);

        return $ts ? gmdate('Y-m-d\TH:i:s\Z', $ts) : null;
    }
}
