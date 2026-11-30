<?php

declare(strict_types=1);

namespace App\Controllers\Api\V1\Admin;

use App\Controllers\Api\V1\BaseApiController;
use App\Services\MediaService;
use CodeIgniter\HTTP\ResponseInterface;

/** Media library endpoints. Thin: validation and logic live in MediaService and the Validation\Media classes. */
class MediaAdminController extends BaseApiController
{
    private function svc(): MediaService
    {
        return new MediaService();
    }

    private function userId(): ?int
    {
        $u = $this->currentUser();

        return $u ? (int) $u->id : null;
    }

    /** POST /api/v1/admin/media (multipart: files[]) */
    public function upload(): ResponseInterface
    {
        $files = [];
        foreach (['files', 'images', 'file'] as $key) {
            $f = $this->request->getFileMultiple($key) ?: $this->request->getFile($key);
            if ($f) {
                $files = array_merge($files, is_array($f) ? $f : [$f]);
            }
        }
        $svc = $this->svc();
        $r   = $svc->upload($files, $this->userId(), $this->request->getIPAddress());

        return $this->respondSuccess(['items' => $r['items'], 'errors' => $r['errors']], lang('Media.uploaded'), $r['created'] > 0 ? 201 : 200);
    }

    /** GET /api/v1/admin/media */
    public function index(): ResponseInterface
    {
        $r = $this->svc()->list($this->request->getGet() ?? []);

        return $this->respondSuccess($r['items'], lang('Media.list_title'), 200, $r['meta']);
    }

    /** GET /api/v1/admin/media/{id} */
    public function show(int $id): ResponseInterface
    {
        $svc = $this->svc();

        return $this->respondSuccess($svc->present($svc->get($id)) + ['usage' => $svc->usageOf($id)]);
    }

    /** PATCH /api/v1/admin/media/{id} */
    public function update(int $id): ResponseInterface
    {
        $body = $this->request->getJSON(true) ?? $this->request->getRawInput() ?? [];

        return $this->respondSuccess(
            $this->svc()->update($id, is_array($body) ? $body : [], $this->userId(), $this->request->getIPAddress()),
            lang('Media.updated')
        );
    }

    /** DELETE /api/v1/admin/media/{id} (soft; 409 with the usage list when in use) */
    public function delete(int $id): ResponseInterface
    {
        $this->svc()->delete($id, $this->userId(), $this->request->getIPAddress());

        return $this->respondSuccess(null, lang('Media.deleted'));
    }

    /** POST /api/v1/admin/media/{id}/restore */
    public function restore(int $id): ResponseInterface
    {
        return $this->respondSuccess($this->svc()->restore($id, $this->userId(), $this->request->getIPAddress()), lang('Media.restored'));
    }

    /** GET /api/v1/admin/media/{id}/usage */
    public function usage(int $id): ResponseInterface
    {
        return $this->respondSuccess($this->svc()->usageOf($id), lang('Media.usage_title'));
    }
}
