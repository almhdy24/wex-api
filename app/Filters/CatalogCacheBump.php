<?php

declare(strict_types=1);

namespace App\Filters;

use App\Libraries\CatalogCache;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * After a successful write that can change public catalog data (admin products, images, prices, rates, settings,
 * categories, brands, promotions, specs; a customer order changes stock), drop the server catalog cache.
 * Applied to api/v1/admin/* and api/v1/orders* (see Config/Filters $filters). GET/HEAD/OPTIONS never bump.
 */
class CatalogCacheBump implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        return null;
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        $method = strtoupper($request->getMethod());
        if (in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
            return null;
        }
        $status = $response->getStatusCode();
        if ($status >= 200 && $status < 300) {
            CatalogCache::bump();
        }
        return null;
    }
}
