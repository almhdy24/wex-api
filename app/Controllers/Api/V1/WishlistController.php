<?php

declare(strict_types=1);

namespace App\Controllers\Api\V1;

use App\Presenters\PublicProductPresenter;
use App\Services\WishlistService;
use App\Validation\Store\WishlistAddRequest;
use CodeIgniter\HTTP\ResponseInterface;

/** Customer favorites. Auth required; everything is scoped to the caller. */
class WishlistController extends BaseApiController
{
    protected WishlistService $wishlist;

    public function __construct(?WishlistService $wishlist = null)
    {
        $this->wishlist = $wishlist ?? new WishlistService();
    }

    /** GET /api/v1/wishlist */
    public function index(): ResponseInterface
    {
        $r = $this->wishlist->list((int) $this->currentUser()->id);

        return $this->respondSuccess(
            ['ids' => $r['ids'], 'items' => PublicProductPresenter::presentCollection($r['products'])],
            lang('Store.wishlist_list')
        )->setHeader('Cache-Control', 'private, no-store');
    }

    /** POST /api/v1/wishlist {product_id} */
    public function add(): ResponseInterface
    {
        $v = WishlistAddRequest::validated($this->getJsonBody());
        $this->wishlist->add((int) $this->currentUser()->id, (int) $v['product_id']);

        return $this->respondSuccess(['product_id' => (int) $v['product_id']], lang('Store.wishlist_added'), 201);
    }

    /** DELETE /api/v1/wishlist/{product_id} */
    public function remove(string $productId): ResponseInterface
    {
        $v = WishlistAddRequest::validated(['product_id' => $productId]);
        $this->wishlist->remove((int) $this->currentUser()->id, (int) $v['product_id']);

        return $this->respondSuccess(null, lang('Store.wishlist_removed'));
    }
}
