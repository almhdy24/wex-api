<?php

namespace App\Controllers\Api\V1;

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
        $data = $svc->publicSchemas($this->str('category'), $this->str('type'));
        $res  = $this->respondSuccess($data, 'نماذج مواصفات المنتجات', 200, SpecSchemaService::meta());

        $etag = '"' . md5((string) json_encode($data)) . '"';
        $res->setHeader('ETag', $etag)->setHeader('Cache-Control', 'public, max-age=300');
        if ($this->request->getHeaderLine('If-None-Match') === $etag) {
            return $this->response->setStatusCode(304)->setBody('')->setHeader('ETag', $etag)->setHeader('Cache-Control', 'public, max-age=300');
        }
        return $res;
    }

    private function str(string $k): ?string
    {
        $v = $this->request->getGet($k);
        return is_string($v) && preg_match('/^[a-z0-9_]{1,40}$/', $v) ? $v : null;
    }
}
