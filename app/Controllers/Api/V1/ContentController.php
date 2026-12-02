<?php

namespace App\Controllers\Api\V1;

use App\Services\ContentService;
use App\Services\PageService;
use CodeIgniter\HTTP\ResponseInterface;

class ContentController extends BaseApiController
{
    protected ContentService $service;

    public function __construct(?ContentService $service = null)
    {
        $this->service = $service ?? new ContentService();
    }

    /**
     * GET /api/v1/hero-slides or /api/v1/content/hero-slides
     */
    public function heroSlides(): ResponseInterface
    {
        $slides = $this->service->getActiveHeroSlides();
        $data = array_map(static fn($s) => self::withDuration($s->toArray(), ['title', 'subtitle']), $slides);
        return $this->respondSuccess($data);
    }

    /**
     * GET /api/v1/home-sections or /api/v1/content/home-sections
     */
    public function homeSections(): ResponseInterface
    {
        $sections = $this->service->getActiveHomeSections();
        $data = array_map(static fn($s) => $s->toArray(), $sections);
        return $this->respondSuccess($data);
    }

    /**
     * GET /api/v1/faq or /api/v1/content/faq
     */
    public function faq(): ResponseInterface
    {
        $items = $this->service->getActiveFaqItems();
        $data = array_map(static fn($item) => self::withDuration($item->toArray(), ['question', 'answer']), $items);
        return $this->respondSuccess($data);
    }

    /**
     * GET /api/v1/pages or /api/v1/content/pages: active pages (id, slug, title, updated_at).
     */
    public function pages(): ResponseInterface
    {
        $pages = (new PageService())->getActivePages();

        return $this->respondSuccess(array_map(static fn ($p) => $p->toArray(), $pages));
    }

    /**
     * GET /api/v1/pages/overrides: slugs the admin has published (active, non-empty body) with title and updated_at.
     */
    public function pageOverrides(): ResponseInterface
    {
        $res = $this->respondSuccess((new PageService())->overrides());

        return \App\Libraries\HttpCache::apply($this->request, $res, 60, 120);
    }

    /**
     * GET /api/v1/pages/(:segment)[?lang=en]: {slug,title,body,effective_date,updated_at,etag,lang}. 404 when missing,
     * inactive or empty. Validators: ETag + `public, max-age=300, must-revalidate`; a matching If-None-Match gets 304.
     */
    public function page(string $slug): ResponseInterface
    {
        $svc  = new PageService();
        $page = $svc->getPageBySlug($slug);
        $lang = strtolower((string) $this->request->getGet('lang')) === 'en' ? 'en' : 'ar';
        $data = $svc->publicShape($page, $lang);
        $res  = $this->respondSuccess($data);

        return \App\Libraries\HttpCache::apply($this->request, $res, 300, 0, $data['etag'], true);
    }

    /** Admin content may use {{lock_duration}}; customers see the configured duration. */
    private static function withDuration(array $row, array $fields): array
    {
        $hours = (new \App\Services\SettingService())->get('lock_hours', '4');
        foreach ($fields as $f) {
            if (isset($row[$f]) && is_string($row[$f])) {
                $row[$f] = \App\Libraries\ArabicDuration::render($row[$f], $hours);
            }
        }
        return $row;
    }
}
