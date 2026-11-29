<?php

namespace App\Controllers\Api\V1;

use App\Services\NotificationService;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * NotificationController
 *
 * In-app notification endpoints for authenticated users.
 */
class NotificationController extends BaseApiController
{
    protected NotificationService $notificationService;

    public function __construct(?NotificationService $notificationService = null)
    {
        $this->notificationService = $notificationService ?? new NotificationService();
    }

    /**
     * GET /api/v1/notifications
     *
     * List in-app notifications with pagination.
     */
    public function index(): ResponseInterface
    {
        $user = $this->currentUser();
        [$page, $perPage] = $this->getPaginationParams();

        $cursor = $this->request->getGet('cursor');
        $group  = $this->request->getGet('type');
        $result = $this->notificationService->listUserNotifications(
            (int) $user->id,
            $page,
            $perPage,
            ($cursor !== null && $cursor !== '' && ctype_digit((string) $cursor)) ? (int) $cursor : null,
            is_string($group) && $group !== '' ? $group : null
        );

        return $this->respondSuccess(
            $result['items'],
            'قائمة الإشعارات',
            ResponseInterface::HTTP_OK,
            $result['meta']
        );
    }

    /**
     * GET /api/v1/notifications/unread-count
     *
     * Get badge count of unread notifications.
     */
    public function unreadCount(): ResponseInterface
    {
        $user = $this->currentUser();
        $count = $this->notificationService->getUnreadCount((int) $user->id);

        return $this->respondSuccess(['unread_count' => $count], 'عدد الإشعارات غير المقروءة');
    }

    /**
     * PATCH /api/v1/notifications/{id}/read
     *
     * Mark a specific notification as read.
     */
    public function markRead(int $id): ResponseInterface
    {
        $user = $this->currentUser();
        $notification = $this->notificationService->markAsRead($id, (int) $user->id);

        return $this->respondSuccess([
            'id'      => $notification->id,
            'is_read' => true,
            'read_at' => $notification->read_at ? gmdate('Y-m-d\TH:i:s\Z', strtotime($notification->read_at)) : null,
        ], 'تم تحديد الإشعار كمقروء');
    }

    /**
     * POST /api/v1/notifications/mark-all-read
     *
     * Mark all notifications as read for current user.
     */
    public function markAllRead(): ResponseInterface
    {
        $user = $this->currentUser();
        $updatedCount = $this->notificationService->markAllAsRead((int) $user->id);

        return $this->respondSuccess(['marked_read' => $updatedCount], 'تم تحديد جميع الإشعارات كمقروءة');
    }

    /** DELETE /api/v1/notifications/{id} */
    public function delete(int $id): ResponseInterface
    {
        $this->notificationService->deleteNotification($id, (int) $this->currentUser()->id);

        return $this->respondSuccess(null, 'تم حذف الإشعار');
    }

    /** GET /api/v1/notifications/prefs — order_updates | price_lock | promos */
    public function prefs(): ResponseInterface
    {
        return $this->respondSuccess($this->centerPrefs((int) $this->currentUser()->id), 'إعدادات الإشعارات');
    }

    /** PUT /api/v1/notifications/prefs */
    public function updatePrefs(): ResponseInterface
    {
        $uid  = (int) $this->currentUser()->id;
        $body = $this->request->getJSON(true) ?? [];
        $push = new \App\Services\PushService();
        $in   = [];
        if (array_key_exists('order_updates', $body)) {
            $in['order_updates']   = $body['order_updates'];
            $in['payment_updates'] = $body['order_updates'];
        }
        if (array_key_exists('price_lock', $body)) {
            $in['price_lock'] = $body['price_lock'];
        }
        if (array_key_exists('promos', $body)) {
            $in['announcements'] = $body['promos'];
            $in['price_alerts']  = $body['promos'];
        }
        $push->updatePreferences($uid, $in);

        return $this->respondSuccess($this->centerPrefs($uid), 'تم حفظ الإعدادات');
    }

    private function centerPrefs(int $uid): array
    {
        $p = (new \App\Services\PushService())->getPreferences($uid);

        return [
            'order_updates' => $p['order_updates'] && $p['payment_updates'],
            'price_lock'    => $p['price_lock'],
            'promos'        => $p['announcements'],
        ];
    }
}
