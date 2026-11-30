<?php

namespace App\Controllers\Api\V1\Admin;

use App\Controllers\Api\V1\BaseApiController;
use App\Services\IdempotencyService;
use App\Validation\Admin\PushBroadcastRequest;
use App\Services\PushService;
use App\Services\SettingService;
use CodeIgniter\HTTP\ResponseInterface;

class PushAdminController extends BaseApiController
{
    protected PushService $pushService;
    protected SettingService $settingService;

    public function __construct(?PushService $pushService = null, ?SettingService $settingService = null)
    {
        $this->pushService    = $pushService ?? new PushService();
        $this->settingService = $settingService ?? new SettingService();
    }

    /**
     * POST /api/v1/admin/push/broadcast
     *
     * ?dry_run=1 validates and returns the segment recipient counts without sending or consuming the key.
     * Idempotency-Key header: same key + same body replays the first result (Idempotent-Replayed: true),
     * same key + different body is 409 IDEMPOTENCY_KEY_REUSED. Keys last 24 hours.
     */
    public function broadcast(): ResponseInterface
    {
        $in = PushBroadcastRequest::validated($this->getJsonBody());

        if (in_array(strtolower((string) $this->request->getGet('dry_run')), ['1', 'true'], true)) {
            return $this->respondSuccess(
                ['dry_run' => true, 'segment' => $in['segment']] + $this->pushService->previewSegment($in['segment']),
                lang('AdminList.broadcast_preview')
            );
        }

        $send = fn (): array => $this->pushService->broadcast($in['segment'], [
            'type'         => 'announcement',
            'title'        => $in['title'],
            'body'         => $in['body'],
            'url'          => $in['link'],
            'scheduled_at' => $in['scheduled_at'],
        ]);

        $key = trim($this->request->getHeaderLine('Idempotency-Key'));
        if ($key === '') {
            return $this->respondSuccess($send(), lang('AdminList.broadcast_sent'));
        }

        $user = $this->currentUser();
        [$result, $replayed] = (new IdempotencyService())->run(
            (int) $user->id,
            'push_broadcast',
            $key,
            hash('sha256', json_encode($in, JSON_UNESCAPED_UNICODE)),
            $send
        );
        $res = $this->respondSuccess($result, lang($replayed ? 'AdminList.broadcast_replayed' : 'AdminList.broadcast_sent'));

        return $replayed ? $res->setHeader('Idempotent-Replayed', 'true') : $res;
    }

    /**
     * GET /api/v1/admin/push/stats
     */
    public function stats(): ResponseInterface
    {
        return $this->respondSuccess($this->pushService->getStats(), 'إحصائيات الإشعارات');
    }

    /**
     * GET /api/v1/admin/push/log
     */
    public function log(): ResponseInterface
    {
        [$page, $perPage] = $this->getPaginationParams();
        $result = $this->pushService->getLogs($page, $perPage);
        return $this->respondSuccess($result['items'], 'سجل الإشعارات', ResponseInterface::HTTP_OK, $result['meta']);
    }

    /**
     * PUT /api/v1/admin/push/settings
     */
    public function updateSettings(): ResponseInterface
    {
        $body = $this->getJsonBody();
        if (array_key_exists('push_enabled', $body)) {
            $val = filter_var($body['push_enabled'], FILTER_VALIDATE_BOOLEAN) ? '1' : '0';
            $this->settingService->set('push_enabled', $val);
        }

        return $this->respondSuccess([
            'push_enabled' => $this->pushService->isGlobalEnabled(),
        ], 'تم تحديث إعدادات الإشعارات');
    }

    /**
     * GET /api/v1/admin/push/fake-log (non-production testing helper)
     */
    public function fakeLog(): ResponseInterface
    {
        // Was keyed on APP_ENV, which this app never sets.
        if (\App\Libraries\RuntimeEnv::isProduction()) {
            return $this->respondError('غير متاح', 404);
        }

        $path = WRITEPATH . 'logs/fake_push.jsonl';
        if ($this->request->getMethod() === 'DELETE') {
            @unlink($path);
            return $this->respondSuccess(['cleared' => true], 'تم مسح السجل التجريبي');
        }

        $items = [];
        if (is_file($path)) {
            $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
            foreach ($lines as $line) {
                $decoded = json_decode($line, true);
                if (is_array($decoded)) {
                    $items[] = $decoded;
                }
            }
        }

        return $this->respondSuccess($items, 'سجل الإشعارات الوهمية');
    }
}
