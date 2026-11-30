<?php

declare(strict_types=1);

namespace App\Controllers\Api\V1;

use App\Libraries\HttpCache;
use App\Services\CatalogService;
use App\Validation\Catalog\SuggestionsRequest;
use CodeIgniter\HTTP\ResponseInterface;

/** GET /api/v1/search/suggestions?q= : capped (6 products, 4 brands), throttled, cached for a minute. */
class SearchController extends BaseApiController
{
    public function suggestions(): ResponseInterface
    {
        $req = SuggestionsRequest::validated($this->request->getGet());
        $res = $this->respondSuccess((new CatalogService())->suggestions($req['q']), lang('Catalog.msg_suggestions'));

        return HttpCache::apply($this->request, $res, 60);
    }
}
