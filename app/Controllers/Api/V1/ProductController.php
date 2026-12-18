<?php

namespace App\Controllers\Api\V1;

use App\Libraries\CatalogCache;
use App\Libraries\HttpCache;
use App\Presenters\PublicProductPresenter;
use App\Services\CatalogService;
use App\Validation\Catalog\CompareRequest;
use App\Validation\Catalog\ProductFilterRequest;
use App\Validation\Catalog\ProductListRequest;
use App\Services\ProductService;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * ProductController
 *
 * Public endpoints for product browsing, filtering, search, and detail views.
 * Customers only see SDG prices through PublicProductPresenter.
 */
class ProductController extends BaseApiController
{
    protected ProductService $productService;
    protected CatalogService $catalog;

    public function __construct(?ProductService $productService = null)
    {
        $this->productService = $productService ?? new ProductService();
        $this->catalog = new CatalogService($this->productService);
    }

    /**
     * GET /api/v1/products
     *
     * Filters: type, category, brand, condition, min/max_price_sdg, featured, in_stock, deal, q,
     * spec[key]=v. Sort: newest|price_asc|price_desc|featured.
     * Paging: legacy page/per_page, or cursor mode (`cursor` and/or `limit`, max 50).
     */
    public function index(): ResponseInterface
    {
        $req = ProductListRequest::validated($this->request->getGet());

        if ($req['cursor_mode']) {
            $r = CatalogCache::remember('list_cursor', $req, fn () => $this->productService->listPublicProductsCursor($req, $req['cursor'], $req['limit'] ?? 20), stale: $stale);
            $meta = ['limit' => $req['limit'] ?? 20, 'next_cursor' => $r['next_cursor'], 'has_more' => $r['has_more']];
            if ($r['total'] !== null) {
                $meta['total'] = $r['total'];
            }
            $res = $this->respondSuccess(PublicProductPresenter::presentCollection($r['items']), lang('Catalog.msg_products'), 200, $meta);

            return $this->catalogResponse($res, $stale);
        }

        [$page, $perPage] = $this->getPaginationParams();
        $result = CatalogCache::remember('list', [$req, $page, $perPage], fn () => $this->productService->listPublicProducts($req, $page, $perPage), stale: $stale);
        $res = $this->respondPaginated(
            items: PublicProductPresenter::presentCollection($result['items']),
            page: $page,
            perPage: $perPage,
            total: $result['total'],
            message: lang('Catalog.msg_products')
        );

        return $this->catalogResponse($res, $stale);
    }

    /** GET /api/v1/products/facets?category=&type=&spec[ram]=16 ... */
    public function facets(): ResponseInterface
    {
        $req = ProductFilterRequest::validated($this->request->getGet());
        $res = $this->respondSuccess($this->catalog->facets($req), lang('Catalog.msg_facets'));

        return HttpCache::apply($this->request, $res, 60);
    }

    /** GET /api/v1/products/compare?ids=1,2,3 */
    public function compare(): ResponseInterface
    {
        $req = CompareRequest::validated($this->request->getGet());
        $res = $this->respondSuccess($this->catalog->compare($req['ids']), lang('Catalog.msg_compare'));

        return HttpCache::apply($this->request, $res, 60);
    }

    /** GET /api/v1/products/{slug}/related?limit= */
    public function related(string $slug): ResponseInterface
    {
        $limit = (int) $this->request->getGet('limit');
        $res = $this->respondSuccess(CatalogCache::remember('related', [$slug, $limit], fn () => $this->catalog->related($slug, $limit > 0 ? $limit : 8), stale: $stale), lang('Catalog.msg_related'));

        return $this->catalogResponse($res, $stale, 120);
    }

    /** GET /api/v1/products/{id}/user-state: {wishlisted, alert}; 200 with both false for guests (optional Bearer). */
    public function userState(string $idOrSlug): ResponseInterface
    {
        $state = (new \App\Services\ProductUserStateService())->forToken($idOrSlug, $this->request->getHeaderLine('Authorization') ?: null);
        $res   = $this->respondSuccess($state, lang('Catalog.msg_user_state'));

        return $res->setHeader('Cache-Control', 'private, no-store');
    }

    /**
     * GET /api/v1/products/{slug}
     */
    public function show(string $slug): ResponseInterface
    {
        // cached 60 s on the server (invalidated by any admin save) and public 60 s + ETag for browsers and the edge:
        // it was the one catalog read sent no-store, so it could never be cached anywhere
        $presented = CatalogCache::remember('detail', $slug, fn () => PublicProductPresenter::presentDetail($this->productService->getPublicProductDetail($slug)), stale: $stale);

        return $this->catalogResponse($this->respondSuccess($presented, 'تفاصيل الجهاز'), $stale);
    }

    private function catalogResponse(ResponseInterface $response, bool $stale, int $maxAge = 60): ResponseInterface
    {
        if ($stale) {
            return $response->setHeader('Cache-Control', 'no-store')->setHeader('X-Catalog-Stale', '1');
        }
        return HttpCache::apply($this->request, $response, $maxAge);
    }
}
