<?php

namespace App\Controllers\Api\V1;

use App\Exceptions\NotFoundException;
use App\Services\SpecSchemaService;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * GET /api/v1/spec-schema?category=&type= — the single source of truth for product specifications.
 * Public and cacheable; private fields and hidden options are never included.
 */
class SpecSchemaController extends BaseApiController
{
    public function index(): ResponseInterface
    {
        $svc  = new SpecSchemaService();
        $type = $this->str('type');
        if ($type !== null && $svc->isHiddenType($type)) {
            throw new NotFoundException();
        }
        $data = $svc->publicSchemas($this->str('category'), $type);
        $res  = $this->respondSuccess($data, 'نماذج مواصفات المنتجات', 200, SpecSchemaService::meta());

        $etag = '"' . md5((string) json_encode($data)) . '"';
        $res->setHeader('ETag', $etag)->removeHeader('Cache-Control')->setHeader('Cache-Control', 'public, max-age=300');
        if ($this->request->getHeaderLine('If-None-Match') === $etag) {
            // same response object: CORS / request-id decorations are kept
            return $res->setStatusCode(304)->setBody('');
        }
        return $res;
    }

    private function str(string $k): ?string
    {
        $v = $this->request->getGet($k);
        return is_string($v) && preg_match('/^[a-z0-9_]{1,40}$/', $v) ? $v : null;
    }
}
