<?php

declare(strict_types=1);

namespace App\Controllers\Api\V1;

use App\Libraries\HttpCache;
use App\Services\PolicyValuesService;
use CodeIgniter\HTTP\ResponseInterface;

class PolicyController extends BaseApiController
{
    /**
     * GET /api/v1/policies/values: the 13 owner policy values, read-only, public, cacheable.
     * Each value is a string or {ar,en}; unconfirmed values are ''. Edited through PATCH /admin/settings {policy_values}.
     */
    public function values(): ResponseInterface
    {
        return HttpCache::apply($this->request, $this->respondSuccess((new PolicyValuesService())->effective()), 60, 120);
    }
}
